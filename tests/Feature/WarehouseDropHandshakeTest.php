<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\Sender;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WarehouseDropHandshakeTest extends TestCase
{
    use RefreshDatabase;

    private function createCargoFixtures(): array
    {
        $expedition = Expedition::create([
            'name' => 'Jepara Cargo Express',
            'domain_slug' => 'jepara-cargo-test',
            'is_active' => true,
        ]);

        $originWarehouse = Warehouse::create([
            'expedition_id' => $expedition->id,
            'name' => 'Gudang Pusat Jepara',
            'city' => 'Jepara',
            'address' => 'Jl. Soekarno Hatta No. 1, Jepara',
            'phone' => '08111111111',
        ]);

        $destinationWarehouse = Warehouse::create([
            'expedition_id' => $expedition->id,
            'name' => 'Gudang Makassar',
            'city' => 'Makassar',
            'address' => 'Jl. Pettarani No. 88, Makassar',
            'phone' => '08222222222',
        ]);

        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Mebel Jati Abadi',
            'owner_name' => 'Budi',
            'phone' => '081234567890',
            'address' => 'Tahunan, Jepara',
        ]);

        $driver = Driver::create([
            'expedition_id' => $expedition->id,
            'name' => 'Pak Hendra',
            'vehicle_name' => 'Fuso Box K 1234 XY',
            'phone_number' => '081399887766',
        ]);

        $originStaff = User::factory()->create([
            'role' => 'STAFF',
            'expedition_id' => $expedition->id,
            'warehouse_id' => $originWarehouse->id,
        ]);

        $destinationStaff = User::factory()->create([
            'role' => 'STAFF',
            'expedition_id' => $expedition->id,
            'warehouse_id' => $destinationWarehouse->id,
        ]);

        return compact(
            'expedition',
            'originWarehouse',
            'destinationWarehouse',
            'sender',
            'driver',
            'originStaff',
            'destinationStaff'
        );
    }

    private function createShipmentWithKolis(
        Expedition $expedition,
        Sender $sender,
        string $trackingNumber,
        ?int $warehouseId,
        string $shipmentStatus,
        string $koliStatus,
        int $koliCount = 2
    ): Shipment {
        $shipment = Shipment::create([
            'expedition_id' => $expedition->id,
            'tracking_number' => $trackingNumber,
            'sender_id' => $sender->id,
            'recipient_name' => 'Siti Rahma',
            'recipient_phone' => '085211223344',
            'recipient_address' => 'Jl. Pengayoman No. 10',
            'destination_province' => ['name' => 'Sulawesi Selatan'],
            'destination_city' => ['name' => 'Makassar'],
            'destination_district' => ['name' => 'Panakkukang'],
            'current_warehouse_id' => $warehouseId,
            'current_status' => $shipmentStatus,
        ]);

        for ($i = 1; $i <= $koliCount; $i++) {
            Koli::create([
                'shipment_id' => $shipment->id,
                'koli_number' => $i,
                'total_koli' => $koliCount,
                'barcode_id' => "{$trackingNumber}-K{$i}",
                'description' => "Meja Jati Koli {$i}",
                'physical_status' => $koliStatus,
            ]);
        }

        return $shipment->load('kolis');
    }

    public function test_delivery_manifest_with_destination_warehouse_sets_transit_status_and_exposes_destination_to_driver_lintas(): void
    {
        $f = $this->createCargoFixtures();

        $shipment = $this->createShipmentWithKolis(
            $f['expedition'],
            $f['sender'],
            'JC-DROP-001',
            $f['originWarehouse']->id,
            'Di Gudang',
            Koli::STATUS_DI_GUDANG,
            2
        );

        $response = $this->actingAs($f['originStaff'])->post('/manifest', [
            'driver_id' => $f['driver']->id,
            'ekspedisi' => 'Internal',
            'rute' => 'Jepara - Makassar',
            'destination_warehouse_id' => $f['destinationWarehouse']->id,
            'koli_ids' => $shipment->kolis->pluck('id')->all(),
        ]);

        $response->assertRedirect();

        $manifest = Manifest::latest('id')->firstOrFail();
        $this->assertSame($f['originWarehouse']->id, $manifest->origin_warehouse_id);
        $this->assertSame($f['destinationWarehouse']->id, $manifest->destination_warehouse_id);

        $shipment->refresh();
        $this->assertSame('Dalam Perjalanan ke Gudang', $shipment->current_status);
        $this->assertSame(
            2,
            Koli::where('shipment_id', $shipment->id)
                ->where('physical_status', Koli::STATUS_DALAM_PERJALANAN)
                ->count()
        );

        auth()->logout();

        $this->get('/supir/lintas?token='.$manifest->magic_link_token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DriverLintas')
                ->where('manifest.id', $manifest->id)
                ->where('manifest.destination_warehouse.id', $f['destinationWarehouse']->id)
                ->where('manifest.destination_warehouse.name', 'Gudang Makassar')
                ->where('manifest.origin_warehouse.id', $f['originWarehouse']->id)
            );
    }

    public function test_destination_warehouse_staff_can_lookup_and_receive_all_kolis_from_incoming_manifest(): void
    {
        $f = $this->createCargoFixtures();

        $otherWarehouse = Warehouse::create([
            'expedition_id' => $f['expedition']->id,
            'name' => 'Gudang Surabaya',
            'city' => 'Surabaya',
        ]);
        $wrongStaff = User::factory()->create([
            'role' => 'STAFF',
            'expedition_id' => $f['expedition']->id,
            'warehouse_id' => $otherWarehouse->id,
        ]);

        $shipment = $this->createShipmentWithKolis(
            $f['expedition'],
            $f['sender'],
            'JC-DROP-002',
            $f['originWarehouse']->id,
            'Dalam Perjalanan ke Gudang',
            Koli::STATUS_DALAM_PERJALANAN,
            2
        );

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driver']->id,
            'magic_link_token' => 'TOKEN_DROP_MAKASSAR_002',
            'status' => 'IN_TRANSIT',
            'origin_warehouse_id' => $f['originWarehouse']->id,
            'destination_warehouse_id' => $f['destinationWarehouse']->id,
        ]);
        $manifest->kolis()->attach($shipment->kolis->pluck('id')->all());

        // Wrong destination warehouse must be rejected
        $this->actingAs($wrongStaff)
            ->postJson('/inbound/receive-manifest', [
                'token' => $manifest->magic_link_token,
                'receive_all' => false,
            ])
            ->assertStatus(422);

        // Destination warehouse lookup works
        $this->actingAs($f['destinationStaff'])
            ->postJson('/inbound/receive-manifest', [
                'token' => (string) $manifest->id,
                'receive_all' => false,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('manifest.id', $manifest->id)
            ->assertJsonPath('manifest.total_koli', 2);

        // Bulk receive completes handshake and updates warehouse custody
        $this->actingAs($f['destinationStaff'])
            ->postJson('/inbound/receive-manifest', [
                'token' => $manifest->magic_link_token,
                'receive_all' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('manifest.status', 'COMPLETED')
            ->assertJsonPath('completed_manifests.0', $manifest->id);

        $shipment->refresh();
        $manifest->refresh();

        $this->assertSame($f['destinationWarehouse']->id, $shipment->current_warehouse_id);
        $this->assertSame('Di Gudang', $shipment->current_status);
        $this->assertSame('COMPLETED', $manifest->status);
        $this->assertSame(
            2,
            Koli::where('shipment_id', $shipment->id)
                ->where('physical_status', Koli::STATUS_DI_GUDANG)
                ->count()
        );
    }

    public function test_partial_then_full_inbound_scan_transitions_shipment_status_and_completes_manifest(): void
    {
        $f = $this->createCargoFixtures();

        $shipment = $this->createShipmentWithKolis(
            $f['expedition'],
            $f['sender'],
            'JC-DROP-003',
            $f['originWarehouse']->id,
            'Dalam Perjalanan ke Gudang',
            Koli::STATUS_DALAM_PERJALANAN,
            2
        );

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driver']->id,
            'magic_link_token' => 'TOKEN_DROP_MAKASSAR_003',
            'status' => 'IN_TRANSIT',
            'origin_warehouse_id' => $f['originWarehouse']->id,
            'destination_warehouse_id' => $f['destinationWarehouse']->id,
        ]);
        $manifest->kolis()->attach($shipment->kolis->pluck('id')->all());

        [$koli1, $koli2] = $shipment->kolis;

        // First koli scanned at Makassar warehouse
        $this->actingAs($f['destinationStaff'])
            ->postJson('/inbound/scan', [
                'koli_ids' => [$koli1->id],
                'manifest_id' => $manifest->id,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $shipment->refresh();
        $manifest->refresh();
        $koli1->refresh();
        $koli2->refresh();

        $this->assertSame(Koli::STATUS_DI_GUDANG, $koli1->physical_status);
        $this->assertSame(Koli::STATUS_DALAM_PERJALANAN, $koli2->physical_status);
        $this->assertSame($f['destinationWarehouse']->id, $shipment->current_warehouse_id);
        $this->assertSame('Sebagian di Gudang', $shipment->current_status);
        $this->assertSame('IN_TRANSIT', $manifest->status);

        // Second (last) koli scanned -> shipment becomes 'Di Gudang' and manifest COMPLETED
        $this->actingAs($f['destinationStaff'])
            ->postJson('/inbound/scan', [
                'koli_ids' => [$koli2->id],
                'manifest_id' => $manifest->id,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('completed_manifests.0', $manifest->id);

        $shipment->refresh();
        $manifest->refresh();
        $koli2->refresh();

        $this->assertSame(Koli::STATUS_DI_GUDANG, $koli2->physical_status);
        $this->assertSame('Di Gudang', $shipment->current_status);
        $this->assertSame('COMPLETED', $manifest->status);
    }

    public function test_manifest_loading_page_scopes_shipments_to_staff_warehouse(): void
    {
        $f = $this->createCargoFixtures();

        $this->createShipmentWithKolis(
            $f['expedition'],
            $f['sender'],
            'JC-JEPARA-ONLY',
            $f['originWarehouse']->id,
            'Di Gudang',
            Koli::STATUS_DI_GUDANG,
            1
        );

        $this->createShipmentWithKolis(
            $f['expedition'],
            $f['sender'],
            'JC-MAKASSAR-ONLY',
            $f['destinationWarehouse']->id,
            'Di Gudang',
            Koli::STATUS_DI_GUDANG,
            1
        );

        $this->createShipmentWithKolis(
            $f['expedition'],
            $f['sender'],
            'JC-LEGACY-NULL',
            null,
            'Di Gudang',
            Koli::STATUS_DI_GUDANG,
            1
        );

        // Makassar branch staff sees only shipments physically at Makassar warehouse
        $this->actingAs($f['destinationStaff'])
            ->get('/manifest')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manifest')
                ->has('shipments', 1)
                ->where('shipments.0.tracking_number', 'JC-MAKASSAR-ONLY')
            );

        // Origin (Jepara) warehouse staff sees Jepara stock + legacy null warehouse stock, not Makassar
        $this->actingAs($f['originStaff'])
            ->get('/manifest')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manifest')
                ->has('shipments', 2)
            );
    }
}
