<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DriverLoginAndKycTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_login_routes_render_dedicated_driver_login_without_user_list(): void
    {
        $this->get('/supir/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/LoginDriver')
                ->missing('users')
            );

        $this->get('/login?mode=app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/LoginDriver')
                ->missing('users')
            );
    }

    public function test_driver_can_login_with_whatsapp_number_in_08_or_62_format(): void
    {
        User::factory()->create([
            'name' => 'Supir Budi',
            'email' => '628123450000@supir.cargo',
            'phone' => '08123450000',
            'password' => Hash::make('secret123'),
            'role' => 'DRIVER_LINTAS',
        ]);

        // Login using 628... variant
        $this->post('/login', [
            'email' => '628123450000',
            'password' => 'secret123',
        ])->assertRedirect('/supir/lintas');

        $this->assertAuthenticated();
        auth()->logout();

        // Login using 08... variant
        $this->post('/login', [
            'email' => '08123450000',
            'password' => 'secret123',
        ])->assertRedirect('/supir/lintas');

        $this->assertAuthenticated();
    }

    public function test_driver_registration_requires_kyc_photos_and_admin_approval_marks_driver_verified(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Jepara Cargo Express',
            'domain_slug' => 'jce-kyc-test',
            'partnership_token' => 'EXP-KYCTEST1',
            'is_active' => true,
        ]);

        // Missing KTP/selfie rejected
        $this->post('/register-driver', [
            'name' => 'Slamet Riyadi',
            'phone' => '085611223344',
            'nik' => '3320011212910002',
            'vehicle_name' => 'Canter K 4455 XY',
            'role' => 'DRIVER_PICKUP',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertSessionHasErrors(['ktp_photo', 'selfie_photo']);

        // Valid KYC registration succeeds
        $this->post('/register-driver', [
            'name' => 'Slamet Riyadi',
            'phone' => '085611223344',
            'nik' => '3320011212910002',
            'ktp_photo' => UploadedFile::fake()->image('ktp.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie.jpg', 600, 800),
            'vehicle_name' => 'Canter K 4455 XY',
            'role' => 'DRIVER_PICKUP',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'pairing_token' => 'EXP-KYCTEST1',
        ])->assertRedirect('/supir/pickup');

        $driver = Driver::where('name', 'Slamet Riyadi')->firstOrFail();
        $this->assertSame('3320011212910002', $driver->nik);
        $this->assertSame('PENDING', $driver->kyc_status);
        $this->assertNotNull($driver->ktp_photo_path);
        $this->assertNotNull($driver->selfie_photo_path);
        Storage::disk('public')->assertExists($driver->ktp_photo_path);
        Storage::disk('public')->assertExists($driver->selfie_photo_path);

        $expectedPhotoUrl = '/storage/'.ltrim($driver->selfie_photo_path, '/');

        $this->get('/supir/pickup')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverPickup')
                ->where('auth.driver_photo_url', $expectedPhotoUrl)
                ->where('manifest.driver_photo_url', $expectedPhotoUrl)
            );

        $this->getJson('/api/driver/partnerships')
            ->assertOk()
            ->assertJsonPath('driver.selfie_photo_url', $expectedPhotoUrl);

        auth()->logout();

        $admin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        // Admin views partner requests including KYC photos & NIK
        $this->actingAs($admin)
            ->getJson('/api/expedition/partner-requests')
            ->assertOk()
            ->assertJsonPath('requests.0.nik', '3320011212910002')
            ->assertJsonPath('requests.0.kyc_status', 'PENDING');

        $partnership = DriverExpedition::where('driver_id', $driver->id)->firstOrFail();

        // Admin approves -> partnership ACTIVE & KYC becomes VERIFIED
        $this->actingAs($admin)
            ->postJson("/api/expedition/partner-requests/{$partnership->id}/status", [
                'status' => 'ACTIVE',
            ])
            ->assertOk();

        $driver->refresh();
        $this->assertSame('VERIFIED', $driver->kyc_status);
        $this->assertSame($expedition->id, $driver->expedition_id);
    }

    public function test_expedition_code_lookup_and_invalid_token_validation_during_registration(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Jepara Mebel Trans',
            'domain_slug' => 'jmt-lookup',
            'partnership_token' => 'EXP-JMT9988',
            'is_active' => true,
        ]);

        // Valid code & URL lookup work without exposing other expeditions
        $this->getJson('/api/driver/lookup-expedition?token=EXP-JMT9988')
            ->assertOk()
            ->assertJsonPath('expedition.id', $expedition->id)
            ->assertJsonPath('expedition.name', 'Jepara Mebel Trans');

        $this->getJson('/api/driver/lookup-expedition?token='.urlencode('https://cargo.test/register-driver?token=EXP-JMT9988'))
            ->assertOk()
            ->assertJsonPath('expedition.id', $expedition->id);

        $this->getJson('/api/driver/lookup-expedition?token=EXP-INVALID')
            ->assertNotFound();

        // Invalid pairing_token must fail validation and not create orphan user/driver
        $this->post('/register-driver', [
            'name' => 'Supir Salah Kode',
            'phone' => '085611220011',
            'nik' => '3320011212910099',
            'ktp_photo' => UploadedFile::fake()->image('ktp.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie.jpg', 600, 800),
            'vehicle_name' => 'Canter K 1111 XX',
            'role' => 'DRIVER_LINTAS',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'pairing_token' => 'EXP-TIDAKADA',
        ])->assertSessionHasErrors(['pairing_token']);

        $this->assertDatabaseMissing('users', ['phone' => '085611220011']);
        $this->assertDatabaseMissing('drivers', ['nik' => '3320011212910099']);
    }

    public function test_pending_driver_cannot_self_approve_or_claim_manifest_until_approved(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Jepara Kargo Utama',
            'domain_slug' => 'jku-gate',
            'partnership_token' => 'EXP-JKU1122',
            'is_active' => true,
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'DELIVERY',
            'magic_link_token' => 'MNF-GATE-TOKEN',
            'status' => 'PREPARING',
        ]);

        // Register with expedition pairing_token
        $this->post('/register-driver', [
            'name' => 'Rudi Hartono',
            'phone' => '085700112233',
            'nik' => '3320010505920003',
            'ktp_photo' => UploadedFile::fake()->image('ktp.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie.jpg', 600, 800),
            'vehicle_name' => 'L300 K 8877 AB',
            'role' => 'DRIVER_LINTAS',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'pairing_token' => 'EXP-JKU1122',
        ])->assertRedirect('/supir/lintas');

        $driver = Driver::withoutGlobalScope('expedition')->where('nik', '3320010505920003')->firstOrFail();
        $driverUser = User::findOrFail($driver->user_id);
        $partnership = DriverExpedition::where('driver_id', $driver->id)->firstOrFail();

        // Should not be pre-bound before approval
        $this->assertNull($driver->expedition_id);
        $this->assertNull($driverUser->expedition_id);
        $this->assertSame('PENDING', $partnership->status);

        // Pending driver cannot approve themselves
        $this->actingAs($driverUser)
            ->postJson("/api/expedition/partner-requests/{$partnership->id}/status", ['status' => 'ACTIVE'])
            ->assertForbidden();

        // Pending driver cannot claim manifest
        $this->actingAs($driverUser)
            ->postJson('/api/driver/claim-manifest', ['token' => $manifest->magic_link_token])
            ->assertForbidden();

        // Expedition admin sees pending driver even though driver.expedition_id is null
        $admin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/expedition/partner-requests')
            ->assertOk()
            ->assertJsonPath('requests.0.name', 'Rudi Hartono')
            ->assertJsonPath('requests.0.nik', '3320010505920003');

        // Pending driver should NOT appear in assignable drivers for /manifest
        $this->actingAs($admin)
            ->get('/manifest')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manifest')
                ->has('drivers', 0)
            );

        // Approve partnership
        $this->actingAs($admin)
            ->postJson("/api/expedition/partner-requests/{$partnership->id}/status", ['status' => 'ACTIVE'])
            ->assertOk();

        // Now driver appears in /manifest and can claim the manifest
        $this->actingAs($admin)
            ->get('/manifest')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manifest')
                ->has('drivers', 1)
                ->where('drivers.0.name', 'Rudi Hartono')
            );

        $this->actingAs($driverUser->fresh())
            ->postJson('/api/driver/claim-manifest', ['token' => $manifest->magic_link_token])
            ->assertOk();
    }

    public function test_unaffiliated_driver_can_only_be_verified_by_super_admin_and_non_manifest_codes_do_not_match_manifest_id(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Ekspedisi Mandiri Test',
            'domain_slug' => 'emt-test',
            'partnership_token' => 'EXP-1',
            'is_active' => true,
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'DELIVERY',
            'magic_link_token' => 'MNF-REAL-TOKEN',
            'status' => 'PREPARING',
        ]);

        // Register WITHOUT pairing_token (independent driver)
        $this->post('/register-driver', [
            'name' => 'Dedi Kurniawan',
            'phone' => '085899887766',
            'nik' => '3320010909930004',
            'ktp_photo' => UploadedFile::fake()->image('ktp.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie.jpg', 600, 800),
            'vehicle_name' => 'Fuso K 3344 CC',
            'role' => 'DRIVER_LINTAS',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertRedirect('/supir/lintas');

        $driver = Driver::withoutGlobalScope('expedition')->where('nik', '3320010909930004')->firstOrFail();
        $driverUser = User::findOrFail($driver->user_id);

        $this->assertNull($driver->expedition_id);
        $this->assertSame('PENDING', $driver->kyc_status);
        $this->assertDatabaseCount('driver_expeditions', 0);

        // Expedition admin cannot view or verify unaffiliated independent drivers
        $expeditionAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $this->actingAs($expeditionAdmin)
            ->getJson('/api/super-admin/independent-drivers')
            ->assertForbidden();

        $this->actingAs($expeditionAdmin)
            ->postJson("/api/super-admin/independent-drivers/{$driver->id}/status", ['status' => 'VERIFIED'])
            ->assertForbidden();

        auth()->logout();

        // Super Admin views and verifies independent driver
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $this->actingAs($superAdmin)
            ->getJson('/api/super-admin/independent-drivers')
            ->assertOk()
            ->assertJsonPath('drivers.0.name', 'Dedi Kurniawan')
            ->assertJsonPath('stats.pending_count', 1);

        $this->actingAs($superAdmin)
            ->postJson("/api/super-admin/independent-drivers/{$driver->id}/status", ['status' => 'VERIFIED'])
            ->assertOk();

        $this->assertSame('VERIFIED', $driver->fresh()->kyc_status);

        // Scanning an expedition code like EXP-1 in claim-manifest must NOT match Manifest ID 1
        $this->actingAs($driverUser)
            ->postJson('/api/driver/claim-manifest', ['token' => 'EXP-'.$manifest->id])
            ->assertNotFound();

        // Even after Super Admin verifies KYC, independent driver still must be partnered with expedition before claiming its manifest
        $this->actingAs($driverUser)
            ->postJson('/api/driver/claim-manifest', ['token' => $manifest->magic_link_token])
            ->assertForbidden();

        // Independent verified driver scans expedition QR -> creates PENDING partnership -> expedition approves -> can claim manifest
        $this->actingAs($driverUser)
            ->postJson('/api/driver/handshake', ['token' => 'EXP-1'])
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $partnership = DriverExpedition::where('driver_id', $driver->id)
            ->where('expedition_id', $expedition->id)
            ->firstOrFail();

        $this->actingAs($expeditionAdmin)
            ->postJson("/api/expedition/partner-requests/{$partnership->id}/status", ['status' => 'ACTIVE'])
            ->assertOk();

        $this->actingAs($driverUser->fresh())
            ->postJson('/api/driver/claim-manifest', ['token' => $manifest->magic_link_token])
            ->assertOk();
    }

    public function test_super_admin_and_expedition_admin_can_view_driver_verification_page_with_photos_and_counts(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Ekspedisi Verif Test',
            'domain_slug' => 'verif-test',
            'partnership_token' => 'EXP-VERIF1',
            'is_active' => true,
        ]);

        // Independent driver (no token)
        $this->post('/register-driver', [
            'name' => 'Supir Independen Foto',
            'phone' => '085200110011',
            'nik' => '3320010101950001',
            'ktp_photo' => UploadedFile::fake()->image('ktp-ind.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie-ind.jpg', 600, 800),
            'vehicle_name' => 'Canter K 1010 AA',
            'role' => 'DRIVER_LINTAS',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertRedirect('/supir/lintas');

        $independentUser = auth()->user();

        // Driver cannot access /verifikasi-supir
        $this->actingAs($independentUser)
            ->get('/verifikasi-supir')
            ->assertForbidden();

        auth()->logout();

        // Partner driver (with token)
        $this->post('/register-driver', [
            'name' => 'Supir Mitra Foto',
            'phone' => '085200220022',
            'nik' => '3320010202960002',
            'ktp_photo' => UploadedFile::fake()->image('ktp-prt.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie-prt.jpg', 600, 800),
            'vehicle_name' => 'Grandmax K 2020 BB',
            'role' => 'DRIVER_PICKUP',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'pairing_token' => 'EXP-VERIF1',
        ])->assertRedirect('/supir/pickup');

        auth()->logout();

        // Super Admin sees both drivers, photos, and pending independent count
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $this->actingAs($superAdmin)
            ->get('/verifikasi-supir')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverVerification')
                ->where('isSuperAdmin', true)
                ->where('auth.pending_driver_verifications_count', 1)
                ->has('drivers', 2)
                ->where('drivers.0.ktp_photo_url', fn ($url) => str_starts_with($url, '/storage/driver-kyc/ktp/'))
                ->where('drivers.0.selfie_photo_url', fn ($url) => str_starts_with($url, '/storage/driver-kyc/selfie/'))
            );

        // Expedition Admin only sees partner driver for their expedition
        $expeditionAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $this->actingAs($expeditionAdmin)
            ->get('/verifikasi-supir')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverVerification')
                ->where('isSuperAdmin', false)
                ->where('auth.pending_driver_verifications_count', 1)
                ->has('drivers', 1)
                ->where('drivers.0.name', 'Supir Mitra Foto')
                ->where('drivers.0.ktp_photo_url', fn ($url) => str_starts_with($url, '/storage/driver-kyc/ktp/'))
                ->where('drivers.0.selfie_photo_url', fn ($url) => str_starts_with($url, '/storage/driver-kyc/selfie/'))
            );
    }

    public function test_public_storage_fallback_route_serves_kyc_files_and_blocks_traversal(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('selfie-test.jpg', 200, 200);
        $storedPath = $file->store('driver-kyc/selfie', 'public');

        $this->get('/storage/'.$storedPath)
            ->assertOk();

        $this->get('/storage/../.env')
            ->assertNotFound();

        $this->get('/storage/driver-kyc/selfie/non-existent.jpg')
            ->assertNotFound();
    }
}
