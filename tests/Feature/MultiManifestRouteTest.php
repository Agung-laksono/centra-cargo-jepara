<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\Sender;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MultiManifestRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_delivery_driver_receives_multiple_active_manifests_and_can_reorder_and_complete_across_expeditions(): void
    {
        $expA = Expedition::create(['name' => 'Ekspedisi Alpha', 'theme_color' => '#111111']);
        $expB = Expedition::create(['name' => 'Ekspedisi Beta', 'theme_color' => '#222222']);

        $user = User::factory()->create([
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expA->id,
        ]);

        $driver = Driver::create([
            'expedition_id' => $expA->id,
            'user_id' => $user->id,
            'name' => 'Supir Lintas Multi',
            'phone_number' => '081234567801',
            'vehicle_name' => 'Fuso K 1111 AA',
            'kyc_status' => 'VERIFIED',
        ]);

        DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'expedition_id' => $expA->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
        ]);
        DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'expedition_id' => $expB->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
        ]);

        $senderA = Sender::create(['expedition_id' => $expA->id, 'business_name' => 'Toko Alpha']);
        $senderB = Sender::create(['expedition_id' => $expB->id, 'business_name' => 'Toko Beta']);

        $shipmentA = Shipment::create([
            'expedition_id' => $expA->id,
            'tracking_number' => 'RESI-A-001',
            'sender_id' => $senderA->id,
            'recipient_name' => 'Penerima Alpha',
            'recipient_phone' => '0811111111',
            'recipient_address' => 'Jl. Alpha 1',
            'destination_province' => 'Jawa Tengah',
            'destination_city' => 'Semarang',
            'destination_district' => 'Tembalang',
            'payment_type' => 'PREPAID',
            'current_status' => 'Dalam Perjalanan',
        ]);
        $koliA = Koli::create(['shipment_id' => $shipmentA->id, 'koli_number' => 1, 'total_koli' => 1, 'barcode_id' => 'KA-001', 'description' => 'Meja Alpha']);

        $shipmentB = Shipment::create([
            'expedition_id' => $expB->id,
            'tracking_number' => 'RESI-B-001',
            'sender_id' => $senderB->id,
            'recipient_name' => 'Penerima Beta',
            'recipient_phone' => '0822222222',
            'recipient_address' => 'Jl. Beta 2',
            'destination_province' => 'Jawa Tengah',
            'destination_city' => 'Semarang',
            'destination_district' => 'Tembalang',
            'payment_type' => 'COD',
            'total_cod' => 500000,
            'current_status' => 'Dalam Perjalanan',
        ]);
        $koliB = Koli::create(['shipment_id' => $shipmentB->id, 'koli_number' => 1, 'total_koli' => 1, 'barcode_id' => 'KB-001', 'description' => 'Kursi Beta']);

        $manifestA = Manifest::create([
            'expedition_id' => $expA->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'TOKEN-DEL-A',
            'status' => 'IN_TRANSIT',
        ]);
        $manifestA->kolis()->attach([$koliA->id]);

        $manifestB = Manifest::create([
            'expedition_id' => $expB->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'TOKEN-DEL-B',
            'status' => 'IN_TRANSIT',
        ]);
        $manifestB->kolis()->attach([$koliB->id]);

        $this->actingAs($user)
            ->get('/supir/lintas')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverLintas')
                ->where('defaultScope', 'ALL')
                ->has('activeManifests', 2)
            );

        // Reorder across both expeditions (Beta first, then Alpha)
        $this->actingAs($user)
            ->postJson('/api/driver/sync', [
                'action' => 'update_route_order',
                'data' => ['order' => [$shipmentB->id, $shipmentA->id]],
            ])
            ->assertOk();

        $this->assertSame(1, Shipment::withoutGlobalScope('expedition')->find($shipmentB->id)->route_order);
        $this->assertSame(2, Shipment::withoutGlobalScope('expedition')->find($shipmentA->id)->route_order);

        // Complete shipment from Expedition B while user.expedition_id is Expedition A
        $this->actingAs($user)
            ->postJson('/api/driver/sync', [
                'action' => 'selesaikan_antaran',
                'data' => [
                    'id' => $shipmentB->id,
                    'recipient_received_by' => 'Penerima Beta',
                    'payment_method' => 'CASH_DRIVER',
                ],
            ])
            ->assertOk();

        $refreshedB = Shipment::withoutGlobalScope('expedition')->find($shipmentB->id);
        $this->assertSame('Selesai', $refreshedB->current_status);
        $this->assertSame(Shipment::PAYMENT_COLLECTED_BY_DRIVER, $refreshedB->payment_status);
    }

    public function test_pickup_driver_receives_multiple_active_manifests_and_syncs_by_manifest_token(): void
    {
        $expA = Expedition::create(['name' => 'Ekspedisi Jemput 1']);
        $expB = Expedition::create(['name' => 'Ekspedisi Jemput 2']);

        $user = User::factory()->create([
            'role' => 'DRIVER_PICKUP',
            'expedition_id' => $expA->id,
        ]);

        $driver = Driver::create([
            'expedition_id' => $expA->id,
            'user_id' => $user->id,
            'name' => 'Supir Pickup Multi',
            'phone_number' => '081234567802',
            'vehicle_name' => 'Pickup L300',
            'kyc_status' => 'VERIFIED',
        ]);

        $senderA = Sender::create(['expedition_id' => $expA->id, 'business_name' => 'Pengrajin A']);
        $senderB = Sender::create(['expedition_id' => $expB->id, 'business_name' => 'Pengrajin B']);

        $shipmentA = Shipment::create([
            'expedition_id' => $expA->id,
            'tracking_number' => 'PKP-A-001',
            'sender_id' => $senderA->id,
            'recipient_name' => 'Buyer A',
            'recipient_phone' => '0811111',
            'recipient_address' => 'Jakarta',
            'destination_province' => 'DKI Jakarta',
            'destination_city' => 'Jakarta Selatan',
            'destination_district' => 'Kebayoran Baru',
            'current_status' => 'Menunggu Pickup',
        ]);
        $koliA = Koli::create(['shipment_id' => $shipmentA->id, 'koli_number' => 1, 'total_koli' => 1, 'barcode_id' => 'PK-A1', 'description' => 'Bufet']);

        $shipmentB = Shipment::create([
            'expedition_id' => $expB->id,
            'tracking_number' => 'PKP-B-001',
            'sender_id' => $senderB->id,
            'recipient_name' => 'Buyer B',
            'recipient_phone' => '0822222',
            'recipient_address' => 'Bandung',
            'destination_province' => 'Jawa Barat',
            'destination_city' => 'Bandung',
            'destination_district' => 'Coblong',
            'current_status' => 'Menunggu Pickup',
        ]);
        $koliB = Koli::create(['shipment_id' => $shipmentB->id, 'koli_number' => 1, 'total_koli' => 1, 'barcode_id' => 'PK-B1', 'description' => 'Lemari']);

        $manifestA = Manifest::create([
            'expedition_id' => $expA->id,
            'manifest_type' => 'PICKUP',
            'driver_id' => $driver->id,
            'magic_link_token' => 'TOKEN-PKP-A',
            'status' => 'IN_TRANSIT',
        ]);
        $manifestA->kolis()->attach([$koliA->id]);

        $manifestB = Manifest::create([
            'expedition_id' => $expB->id,
            'manifest_type' => 'PICKUP',
            'driver_id' => $driver->id,
            'magic_link_token' => 'TOKEN-PKP-B',
            'status' => 'IN_TRANSIT',
        ]);
        $manifestB->kolis()->attach([$koliB->id]);

        $this->actingAs($user)
            ->get('/supir/pickup')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverPickup')
                ->where('defaultScope', 'ALL')
                ->has('activeManifests', 2)
            );

        // Sync pickup belonging to Expedition B while user.expedition_id is Expedition A
        $this->actingAs($user)
            ->postJson('/api/pickup/sync', [
                'action' => 'selesaikan_pickup',
                'data' => [
                    'token' => 'TOKEN-PKP-B',
                    'sender_id' => $senderB->id,
                    'scanned_barcodes' => ['PK-B1'],
                    'force' => false,
                ],
            ])
            ->assertOk();

        $this->assertSame('Diterima', Shipment::withoutGlobalScope('expedition')->find($shipmentB->id)->current_status);
        $this->assertSame(Koli::STATUS_DI_ANGKUT, Koli::find($koliB->id)->physical_status);
    }
}
