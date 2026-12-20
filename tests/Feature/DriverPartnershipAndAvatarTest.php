<?php

namespace Tests\Feature;

use App\Events\PartnershipStatusUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DriverPartnershipAndAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_deactivating_sole_active_partnership_clears_expedition_binding_and_broadcasts_realtime_event(): void
    {
        Event::fake([PartnershipStatusUpdated::class]);

        $expedition = Expedition::create([
            'name' => 'Ekspedisi Mitra Satu',
            'domain_slug' => 'mitra-satu',
            'partnership_token' => 'EXP-MITRA1',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $driverUser = User::factory()->create([
            'name' => 'Supir Kemitraan',
            'phone' => '081234560001',
            'role' => 'DRIVER_PICKUP',
            'expedition_id' => null,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Kemitraan',
            'phone_number' => '081234560001',
            'nik' => '3320010101900111',
            'kyc_status' => 'PENDING',
            'vehicle_name' => 'Grandmax K 1001 AA',
            'user_id' => $driverUser->id,
            'expedition_id' => null,
        ]);

        $partnership = DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
            'role' => 'DRIVER_PICKUP',
            'status' => 'PENDING',
            'handshake_code' => 'EXP-MITRA1',
        ]);

        // Admin approves partnership -> expedition_id bound
        $this->actingAs($admin)
            ->postJson("/api/expedition/partner-requests/{$partnership->id}/status", [
                'status' => 'ACTIVE',
            ])
            ->assertOk();

        $driver->refresh();
        $driverUser->refresh();
        $this->assertSame($expedition->id, $driver->expedition_id);
        $this->assertSame($expedition->id, $driverUser->expedition_id);

        // Admin deactivates partnership -> expedition_id cleared and event broadcast
        $this->actingAs($admin)
            ->postJson("/api/expedition/partner-requests/{$partnership->id}/status", [
                'status' => 'INACTIVE',
            ])
            ->assertOk()
            ->assertJsonPath('partnership.status', 'INACTIVE');

        $driver->refresh();
        $driverUser->refresh();
        $this->assertNull($driver->expedition_id);
        $this->assertNull($driverUser->expedition_id);

        Event::assertDispatched(PartnershipStatusUpdated::class, function (PartnershipStatusUpdated $event) use ($driver, $driverUser, $expedition) {
            $channelNames = array_map(fn ($ch) => $ch->name, $event->broadcastOn());

            return $event->status === 'INACTIVE'
                && $event->driverId === $driver->id
                && $event->userId === $driverUser->id
                && in_array('user.'.$driverUser->id, $channelNames, true)
                && in_array('driver.'.$driver->id, $channelNames, true)
                && in_array('expeditions', $channelNames, true)
                && in_array('expedition.'.$expedition->id, $channelNames, true);
        });

        // Driver partnerships API immediately reflects expedition_id = null and INACTIVE status
        $this->actingAs($driverUser)
            ->getJson('/api/driver/partnerships')
            ->assertOk()
            ->assertJsonPath('driver.expedition_id', null)
            ->assertJsonPath('partnerships.0.status', 'INACTIVE');
    }

    public function test_deactivating_one_partnership_falls_back_to_remaining_active_partnership(): void
    {
        $expOne = Expedition::create([
            'name' => 'Ekspedisi A',
            'domain_slug' => 'exp-a-multi',
            'partnership_token' => 'EXP-MULTI1',
            'is_active' => true,
        ]);
        $expTwo = Expedition::create([
            'name' => 'Ekspedisi B',
            'domain_slug' => 'exp-b-multi',
            'partnership_token' => 'EXP-MULTI2',
            'is_active' => true,
        ]);

        $adminOne = User::factory()->create(['role' => 'ADMIN', 'expedition_id' => $expOne->id]);
        $driverUser = User::factory()->create([
            'name' => 'Supir Multi Mitra',
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expOne->id,
        ]);
        $driver = Driver::create([
            'name' => 'Supir Multi Mitra',
            'phone_number' => '081234560002',
            'kyc_status' => 'VERIFIED',
            'vehicle_name' => 'CDD K 2002 BB',
            'user_id' => $driverUser->id,
            'expedition_id' => $expOne->id,
        ]);

        $pOne = DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'expedition_id' => $expOne->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
            'partnered_at' => now()->subDay(),
        ]);
        DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'expedition_id' => $expTwo->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
            'partnered_at' => now(),
        ]);

        $this->actingAs($adminOne)
            ->postJson("/api/expedition/partner-requests/{$pOne->id}/status", [
                'status' => 'INACTIVE',
            ])
            ->assertOk();

        $driver->refresh();
        $driverUser->refresh();
        $this->assertSame($expTwo->id, $driver->expedition_id);
        $this->assertSame($expTwo->id, $driverUser->expedition_id);
    }

    public function test_driver_can_upload_lightweight_profile_avatar_without_removing_kyc_selfie(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Ekspedisi Avatar',
            'domain_slug' => 'exp-avatar',
            'partnership_token' => 'EXP-AVATAR1',
            'is_active' => true,
        ]);

        $driverUser = User::factory()->create([
            'name' => 'Supir Foto',
            'phone' => '081234560003',
            'role' => 'DRIVER_PICKUP',
            'expedition_id' => $expedition->id,
        ]);

        $kycSelfiePath = 'kyc/selfies/original-selfie.jpg';
        Storage::disk('public')->put($kycSelfiePath, 'kyc-selfie-content');

        $driver = Driver::create([
            'name' => 'Supir Foto',
            'phone_number' => '081234560003',
            'kyc_status' => 'VERIFIED',
            'selfie_photo_path' => $kycSelfiePath,
            'vehicle_name' => 'L300 K 3003 CC',
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
        ]);

        // Upload large dimension image -> server optimizes to lightweight <= 400x400
        $firstUpload = UploadedFile::fake()->image('profile1.jpg', 1600, 1200);
        $res1 = $this->actingAs($driverUser)
            ->post('/api/driver/profile/avatar', [
                'avatar' => $firstUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $driver->refresh();
        $driverUser->refresh();

        $firstPath = $driver->avatar_path;
        $this->assertNotNull($firstPath);
        Storage::disk('public')->assertExists($firstPath);
        Storage::disk('public')->assertExists($kycSelfiePath);

        $expectedFirstUrl = '/storage/'.ltrim($firstPath, '/');
        $res1->assertJsonPath('avatar_url', $expectedFirstUrl);
        $this->assertSame($expectedFirstUrl, $driverUser->avatar_url);

        if (function_exists('getimagesizefromstring')) {
            $storedBytes = Storage::disk('public')->get($firstPath);
            $dims = @getimagesizefromstring($storedBytes);
            if (is_array($dims)) {
                $this->assertLessThanOrEqual(400, $dims[0]);
                $this->assertLessThanOrEqual(400, $dims[1]);
            }
        }

        // Inertia & partnerships API prioritize newly uploaded avatar over KYC selfie
        $this->actingAs($driverUser)
            ->get('/supir/pickup')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.driver_photo_url', $expectedFirstUrl)
                ->where('manifest.driver_photo_url', $expectedFirstUrl)
            );

        $this->actingAs($driverUser)
            ->getJson('/api/driver/partnerships')
            ->assertOk()
            ->assertJsonPath('driver.avatar_url', $expectedFirstUrl);

        // Re-uploading replaces previous avatar file without deleting KYC selfie
        $secondUpload = UploadedFile::fake()->image('profile2.png', 900, 900);
        $this->actingAs($driverUser)
            ->post('/api/driver/profile/avatar', [
                'avatar' => $secondUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $driver->refresh();
        $this->assertNotSame($firstPath, $driver->avatar_path);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($driver->avatar_path);
        Storage::disk('public')->assertExists($kycSelfiePath);
    }

    public function test_blocked_driver_cannot_upload_profile_avatar(): void
    {
        Storage::fake('public');

        $driverUser = User::factory()->create([
            'name' => 'Supir Blokir',
            'role' => 'DRIVER_PICKUP',
        ]);

        Driver::create([
            'name' => 'Supir Blokir',
            'phone_number' => '081234560004',
            'kyc_status' => 'VERIFIED',
            'is_blocked' => true,
            'blocked_reason' => 'Pelanggaran',
            'vehicle_name' => 'L300',
            'user_id' => $driverUser->id,
        ]);

        $this->actingAs($driverUser)
            ->post('/api/driver/profile/avatar', [
                'avatar' => UploadedFile::fake()->image('avatar.jpg', 500, 500),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }
}
