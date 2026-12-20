<?php

namespace Tests\Feature;

use App\Events\DriverBlockStatusUpdated;
use App\Http\Controllers\DriverOnboardingController;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DriverBlockingTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admin_can_block_and_unblock_driver_and_reason_is_persisted(): void
    {
        Event::fake([DriverBlockStatusUpdated::class]);

        $expedition = Expedition::create([
            'name' => 'Jepara Express',
            'domain_slug' => 'je-block-test',
            'partnership_token' => 'EXP-BLK111',
            'is_active' => true,
        ]);

        $superAdmin = User::factory()->create([
            'role' => 'SUPER_ADMIN',
            'expedition_id' => null,
        ]);

        $expeditionAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $driverUser = User::factory()->create([
            'name' => 'Supir Uji Blokir',
            'phone' => '081122334455',
            'role' => 'DRIVER_PICKUP',
            'expedition_id' => $expedition->id,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Uji Blokir',
            'phone_number' => '081122334455',
            'nik' => '3320010101900099',
            'kyc_status' => 'VERIFIED',
            'vehicle_name' => 'K 1234 AB',
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
        ]);

        // Expedition admin cannot globally block a driver
        $this->actingAs($expeditionAdmin)
            ->postJson("/api/super-admin/drivers/{$driver->id}/block", [
                'is_blocked' => true,
                'reason' => 'Tidak berhak',
            ])
            ->assertForbidden();

        // Super Admin blocks driver with reason
        $this->actingAs($superAdmin)
            ->postJson("/api/super-admin/drivers/{$driver->id}/block", [
                'is_blocked' => true,
                'reason' => 'Pelanggaran SOP pengiriman barang.',
            ])
            ->assertOk()
            ->assertJsonPath('driver.is_blocked', true)
            ->assertJsonPath('driver.blocked_reason', 'Pelanggaran SOP pengiriman barang.');

        $driver->refresh();
        $this->assertTrue($driver->isBlocked());
        $this->assertSame('Pelanggaran SOP pengiriman barang.', $driver->blocked_reason);
        $this->assertNotNull($driver->blocked_at);
        $this->assertSame($superAdmin->id, $driver->blocked_by);

        Event::assertDispatched(DriverBlockStatusUpdated::class, function ($event) use ($driver) {
            return $event->driverId === $driver->id && $event->isBlocked === true;
        });

        // Assignable list excludes blocked driver
        $assignable = DriverOnboardingController::getAssignableDriversForUser($expeditionAdmin);
        $this->assertFalse($assignable->contains('id', $driver->id));

        // Super Admin unblocks driver
        $this->actingAs($superAdmin)
            ->postJson("/api/super-admin/drivers/{$driver->id}/block", [
                'is_blocked' => false,
            ])
            ->assertOk()
            ->assertJsonPath('driver.is_blocked', false);

        $driver->refresh();
        $this->assertFalse($driver->isBlocked());
        $this->assertNull($driver->blocked_reason);
        $this->assertNull($driver->blocked_at);
    }

    public function test_blocked_driver_can_still_enter_blocked_screen_but_cannot_perform_actions_or_reregister(): void
    {
        Storage::fake('public');

        $expedition = Expedition::create([
            'name' => 'Cargo Blokir Test',
            'domain_slug' => 'cargo-blk-test',
            'partnership_token' => 'EXP-BLK222',
            'is_active' => true,
        ]);

        $driverUser = User::factory()->create([
            'name' => 'Supir Terblokir',
            'email' => '628199887766@supir.cargo',
            'phone' => '08199887766',
            'password' => Hash::make('secret123'),
            'role' => 'DRIVER_PICKUP',
            'expedition_id' => $expedition->id,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Terblokir',
            'phone_number' => '08199887766',
            'nik' => '3320010505950077',
            'kyc_status' => 'VERIFIED',
            'is_blocked' => true,
            'blocked_at' => now(),
            'blocked_reason' => 'Akun ditangguhkan sementara.',
            'vehicle_name' => 'K 9988 ZZ',
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
        ]);

        DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
            'role' => 'DRIVER_PICKUP',
            'status' => 'ACTIVE',
            'partnered_at' => now(),
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'PICKUP',
            'status' => 'PREPARING',
            'magic_link_token' => 'MNF-BLK-001',
        ]);

        // Blocked driver can login so they see the full-screen blocked notice
        $this->post('/login', [
            'email' => '08199887766',
            'password' => 'secret123',
        ])->assertRedirect('/supir/pickup');

        $this->actingAs($driverUser)
            ->get('/supir/pickup')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverPickup')
                ->where('auth.driver_block.is_blocked', true)
                ->where('auth.driver_block.reason', 'Akun ditangguhkan sementara.')
            );

        $this->actingAs($driverUser)
            ->getJson('/api/driver/partnerships')
            ->assertOk()
            ->assertJsonPath('driver.is_blocked', true)
            ->assertJsonPath('driver.blocked_reason', 'Akun ditangguhkan sementara.');

        // Operational endpoints return 403
        $this->actingAs($driverUser)
            ->postJson('/api/driver/claim-manifest', ['token' => 'MNF-BLK-001'])
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);

        $this->actingAs($driverUser)
            ->postJson('/api/driver/handshake', ['token' => 'EXP-BLK222'])
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);

        $this->actingAs($driverUser)
            ->postJson('/api/driver/vehicles', ['name' => 'K 1111 AA'])
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);

        $this->actingAs($driverUser)
            ->postJson('/api/driver/sync', ['action' => 'update_route_order', 'data' => ['order' => [1]]])
            ->assertForbidden();

        // Cannot bypass block by registering again with same phone or NIK
        auth()->logout();

        $this->post('/register-driver', [
            'name' => 'Supir Daftar Ulang',
            'phone' => '087700112233',
            'nik' => '3320010505950077',
            'ktp_photo' => UploadedFile::fake()->image('ktp.jpg', 600, 400),
            'selfie_photo' => UploadedFile::fake()->image('selfie.jpg', 600, 800),
            'vehicle_name' => 'K 2233 CC',
            'role' => 'DRIVER_PICKUP',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertSessionHasErrors('nik');
    }
}
