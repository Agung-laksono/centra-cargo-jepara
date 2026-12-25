<?php

namespace Tests\Feature;

use App\Events\DriverLocationUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DriverLocationTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_location_persists_to_database_and_broadcasts_when_manifest_is_in_transit(): void
    {
        Event::fake([DriverLocationUpdated::class]);

        $expedition = Expedition::create([
            'name' => 'Sexy Cargo',
            'domain_slug' => 'sexy-cargo',
            'partnership_token' => 'EXP-SEXY01',
            'is_active' => true,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Sexy',
            'vehicle_name' => 'Canter K 8899 SC',
            'phone_number' => '081234567890',
            'expedition_id' => $expedition->id,
            'kyc_status' => 'VERIFIED',
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'vehicle_name' => $driver->vehicle_name,
            'magic_link_token' => 'tok-in-transit-123',
            'status' => 'IN_TRANSIT',
        ]);

        $this->postJson('/api/driver/location', [
            'token' => $manifest->magic_link_token,
            'lat' => -6.5912345,
            'lng' => 110.6789012,
        ])->assertOk()->assertJsonPath('status', 'success');

        $driver->refresh();

        $this->assertEqualsWithDelta(-6.5912345, (float) $driver->last_lat, 0.00001);
        $this->assertEqualsWithDelta(110.6789012, (float) $driver->last_lng, 0.00001);
        $this->assertNotNull($driver->last_location_update);

        Event::assertDispatched(DriverLocationUpdated::class, function (DriverLocationUpdated $event) use ($driver, $expedition) {
            $channelNames = array_map(fn ($channel) => $channel->name, $event->broadcastOn());

            return (int) $event->driverId === (int) $driver->id
                && in_array('expedition.'.$expedition->id, $channelNames, true)
                && in_array('driver-locations', $channelNames, true);
        });
    }

    public function test_driver_location_is_rejected_when_manifest_is_not_in_transit(): void
    {
        Event::fake([DriverLocationUpdated::class]);

        $expedition = Expedition::create([
            'name' => 'Sexy Cargo',
            'domain_slug' => 'sexy-cargo-inactive',
            'partnership_token' => 'EXP-SEXY02',
            'is_active' => true,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Standby',
            'vehicle_name' => 'Grandmax K 1122 AA',
            'phone_number' => '081234500001',
            'expedition_id' => $expedition->id,
            'kyc_status' => 'VERIFIED',
        ]);

        foreach (['PREPARING', 'COMPLETED', 'SELESAI', 'CANCELLED'] as $status) {
            $manifest = Manifest::create([
                'expedition_id' => $expedition->id,
                'manifest_type' => 'PICKUP',
                'driver_id' => $driver->id,
                'magic_link_token' => 'tok-'.strtolower($status),
                'status' => $status,
            ]);

            $this->postJson('/api/driver/location', [
                'token' => $manifest->magic_link_token,
                'lat' => -6.5912,
                'lng' => 110.6789,
            ])->assertStatus(422)->assertJsonPath('status', 'inactive_manifest');
        }

        $driver->refresh();
        $this->assertNull($driver->last_lat);
        $this->assertNull($driver->last_lng);
        Event::assertNotDispatched(DriverLocationUpdated::class);
    }

    public function test_blocked_driver_cannot_update_location(): void
    {
        $expedition = Expedition::create([
            'name' => 'Sexy Cargo',
            'domain_slug' => 'sexy-cargo-blocked',
            'partnership_token' => 'EXP-SEXY03',
            'is_active' => true,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Diblokir',
            'vehicle_name' => 'Box K 9900 ZZ',
            'phone_number' => '081234500002',
            'expedition_id' => $expedition->id,
            'kyc_status' => 'VERIFIED',
            'is_blocked' => true,
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'tok-blocked-driver',
            'status' => 'IN_TRANSIT',
        ]);

        $this->postJson('/api/driver/location', [
            'token' => $manifest->magic_link_token,
            'lat' => -6.5912,
            'lng' => 110.6789,
        ])->assertForbidden()->assertJsonPath('status', 'blocked');
    }

    public function test_lokasi_supir_shows_partner_driver_with_active_manifest_even_when_primary_expedition_differs(): void
    {
        $firstExpedition = Expedition::create([
            'name' => 'Jepara Cargo',
            'domain_slug' => 'jepara-cargo-loc',
            'partnership_token' => 'EXP-JC01',
            'is_active' => true,
        ]);

        $sexyCargo = Expedition::create([
            'name' => 'Sexy Cargo',
            'domain_slug' => 'sexy-cargo-loc',
            'partnership_token' => 'EXP-SC01',
            'is_active' => true,
        ]);

        $sexyAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $sexyCargo->id,
        ]);

        // Driver registered with firstExpedition as primary expedition_id, partnered with Sexy Cargo
        $partnerDriver = Driver::create([
            'name' => 'Supir Mitra Lintas Ekspedisi',
            'vehicle_name' => 'Fuso K 7788 SC',
            'phone_number' => '081399887766',
            'expedition_id' => $firstExpedition->id,
            'kyc_status' => 'VERIFIED',
            'last_lat' => -6.6001,
            'last_lng' => 110.6701,
            'last_location_update' => now(),
        ]);

        DriverExpedition::create([
            'driver_id' => $partnerDriver->id,
            'expedition_id' => $sexyCargo->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
            'partnered_at' => now(),
        ]);

        Manifest::create([
            'expedition_id' => $sexyCargo->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $partnerDriver->id,
            'magic_link_token' => 'tok-sexy-active',
            'status' => 'IN_TRANSIT',
        ]);

        // Another driver at Sexy Cargo with only COMPLETED manifest (no active manifest) should not appear
        $standbyDriver = Driver::create([
            'name' => 'Supir Tanpa Manifest Aktif',
            'vehicle_name' => 'Pick Up K 4433 XX',
            'phone_number' => '081399887700',
            'expedition_id' => $sexyCargo->id,
            'kyc_status' => 'VERIFIED',
            'last_lat' => -6.6101,
            'last_lng' => 110.6801,
            'last_location_update' => now(),
        ]);

        Manifest::create([
            'expedition_id' => $sexyCargo->id,
            'manifest_type' => 'PICKUP',
            'driver_id' => $standbyDriver->id,
            'magic_link_token' => 'tok-sexy-completed',
            'status' => 'COMPLETED',
        ]);

        $this->actingAs($sexyAdmin)
            ->get('/lokasi-supir')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('LokasiSupir')
                ->has('drivers_location', 1)
                ->where('drivers_location.0.id', $partnerDriver->id)
                ->where('drivers_location.0.name', 'Supir Mitra Lintas Ekspedisi')
            );

        // First expedition admin should not see Sexy Cargo's active manifest driver if no active manifest at firstExpedition
        $firstAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $firstExpedition->id,
        ]);

        $this->actingAs($firstAdmin)
            ->get('/lokasi-supir')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('LokasiSupir')
                ->has('drivers_location', 0)
            );
    }
}
