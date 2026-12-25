<?php

namespace Tests\Feature;

use App\Events\DriverLocationUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\DriverLocationLog;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\Sender;
use App\Models\Shipment;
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
            'avatar_path' => 'driver-avatars/partner-driver.jpg',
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
                ->where('drivers_location.0.avatar_url', '/storage/driver-avatars/partner-driver.jpg')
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

    public function test_admin_can_fetch_active_in_transit_manifests_with_shipments_for_driver_on_lokasi_supir(): void
    {
        $sexyCargo = Expedition::create([
            'name' => 'Sexy Cargo',
            'domain_slug' => 'sexy-cargo-manifest-detail',
            'partnership_token' => 'EXP-SCMD01',
            'is_active' => true,
        ]);

        $otherExpedition = Expedition::create([
            'name' => 'Ekspedisi Lain',
            'domain_slug' => 'other-manifest-detail',
            'partnership_token' => 'EXP-OTMD01',
            'is_active' => true,
        ]);

        $sexyAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $sexyCargo->id,
        ]);

        $driverUser = User::factory()->create([
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $sexyCargo->id,
        ]);

        $driver = Driver::create([
            'name' => 'Fian munazar',
            'vehicle_name' => 'Canter K 1234 SC',
            'phone_number' => '081355667788',
            'expedition_id' => $sexyCargo->id,
            'user_id' => $driverUser->id,
            'kyc_status' => 'VERIFIED',
        ]);

        $sender = Sender::create([
            'expedition_id' => $sexyCargo->id,
            'business_name' => 'Mebel Jaya Jepara',
            'owner_name' => 'Pak Jaya',
            'phone' => '081122334455',
            'address' => 'Jl. Pemuda No. 10',
        ]);

        $shipment = Shipment::create([
            'expedition_id' => $sexyCargo->id,
            'sender_id' => $sender->id,
            'tracking_number' => 'SC-RESI-001',
            'recipient_name' => 'Budi Penerima',
            'recipient_phone' => '081987654321',
            'recipient_address' => 'Jl. Merdeka 1',
            'destination_province' => 'Jawa Timur',
            'destination_city' => 'Surabaya',
            'destination_district' => 'Gubeng',
            'payment_type' => 'COD',
            'total_cod' => 500000,
            'current_status' => 'Dalam Perjalanan',
        ]);

        $koli = Koli::create([
            'shipment_id' => $shipment->id,
            'koli_number' => 1,
            'total_koli' => 1,
            'barcode_id' => 'SC-KOLI-001',
            'description' => 'Kursi Jati',
            'physical_status' => Koli::STATUS_DALAM_PERJALANAN,
        ]);

        $activeManifest = Manifest::create([
            'expedition_id' => $sexyCargo->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'vehicle_name' => 'Canter K 1234 SC',
            'magic_link_token' => 'tok-active-detail',
            'status' => 'IN_TRANSIT',
        ]);
        $activeManifest->kolis()->attach($koli->id);

        // PREPARING and COMPLETED manifests, plus IN_TRANSIT belonging to another expedition, must not leak
        Manifest::create([
            'expedition_id' => $sexyCargo->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'tok-preparing-detail',
            'status' => 'PREPARING',
        ]);
        Manifest::create([
            'expedition_id' => $otherExpedition->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'tok-other-exp-detail',
            'status' => 'IN_TRANSIT',
        ]);

        $this->actingAs($sexyAdmin)
            ->getJson("/api/lokasi-supir/drivers/{$driver->id}/manifests")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'manifests')
            ->assertJsonPath('manifests.0.id', $activeManifest->id)
            ->assertJsonPath('manifests.0.manifest_type', 'DELIVERY')
            ->assertJsonPath('manifests.0.total_shipments', 1)
            ->assertJsonPath('manifests.0.total_kolis', 1)
            ->assertJsonPath('manifests.0.total_cod', 500000)
            ->assertJsonPath('manifests.0.shipments.0.tracking_number', 'SC-RESI-001')
            ->assertJsonPath('manifests.0.shipments.0.party_name', 'Budi Penerima')
            ->assertJsonPath('manifests.0.shipments.0.destination', 'Surabaya');

        // Driver role cannot access admin manifest lookup endpoint
        $this->actingAs($driverUser)
            ->getJson("/api/lokasi-supir/drivers/{$driver->id}/manifests")
            ->assertForbidden();
    }

    public function test_driver_location_updates_record_breadcrumb_logs_and_route_context_returns_stops_and_trail(): void
    {
        $expedition = Expedition::create([
            'name' => 'Sexy Cargo',
            'domain_slug' => 'sexy-cargo-route-ctx',
            'partnership_token' => 'EXP-SCRC01',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $driver = Driver::create([
            'name' => 'Fian munazar',
            'vehicle_name' => 'Canter K 1234 SC',
            'phone_number' => '081355667788',
            'expedition_id' => $expedition->id,
            'kyc_status' => 'VERIFIED',
        ]);

        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Jati Jaya',
            'owner_name' => 'Pak Jati',
            'phone' => '0811001100',
            'address' => 'Jl. Jepara Raya 1',
            'latitude' => -6.5888,
            'longitude' => 110.6684,
        ]);

        $shipment = Shipment::create([
            'expedition_id' => $expedition->id,
            'sender_id' => $sender->id,
            'tracking_number' => 'SC-ROUTE-001',
            'recipient_name' => 'Ibu Sari',
            'recipient_phone' => '081999888777',
            'recipient_address' => 'Jl. Ahmad Yani 9',
            'destination_province' => 'Jawa Tengah',
            'destination_city' => 'Semarang',
            'destination_district' => 'Tembalang',
            'latitude' => -7.0512,
            'longitude' => 110.4381,
            'payment_type' => 'COD',
            'total_cod' => 750000,
            'current_status' => 'Dalam Perjalanan',
        ]);

        $koli = Koli::create([
            'shipment_id' => $shipment->id,
            'koli_number' => 1,
            'total_koli' => 1,
            'barcode_id' => 'SC-RT-001',
            'description' => 'Lemari Jati',
            'physical_status' => Koli::STATUS_DALAM_PERJALANAN,
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'tok-route-ctx-01',
            'status' => 'IN_TRANSIT',
        ]);
        $manifest->kolis()->attach($koli->id);

        // First GPS point recorded
        $this->postJson('/api/driver/location', [
            'token' => $manifest->magic_link_token,
            'lat' => -6.5910,
            'lng' => 110.6710,
        ])->assertOk();

        // Nearly identical point within 60s should not duplicate log
        $this->postJson('/api/driver/location', [
            'token' => $manifest->magic_link_token,
            'lat' => -6.59101,
            'lng' => 110.67101,
        ])->assertOk();

        // Moved significantly -> second breadcrumb recorded
        $this->postJson('/api/driver/location', [
            'token' => $manifest->magic_link_token,
            'lat' => -6.6200,
            'lng' => 110.6900,
        ])->assertOk();

        $this->assertSame(2, DriverLocationLog::where('driver_id', $driver->id)->where('manifest_id', $manifest->id)->count());

        $this->actingAs($admin)
            ->get('/lokasi-supir')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('LokasiSupir')
                ->where('drivers_location.0.wa_url', 'https://wa.me/6281355667788')
                ->where('drivers_location.0.tel_url', 'tel:081355667788')
                ->where('drivers_location.0.progress_completed', 0)
                ->where('drivers_location.0.progress_total', 1)
                ->where('drivers_location.0.total_cod_active', 750000)
            );

        $this->actingAs($admin)
            ->getJson("/api/lokasi-supir/drivers/{$driver->id}/route-context")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'stops')
            ->assertJsonPath('stops.0.title', 'Ibu Sari')
            ->assertJsonPath('stops.0.kind', 'delivery')
            ->assertJsonCount(2, 'trail');
    }
}
