<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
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
    }
}
