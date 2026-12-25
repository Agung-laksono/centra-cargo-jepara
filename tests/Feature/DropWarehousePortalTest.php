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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DropWarehousePortalTest extends TestCase
{
    use RefreshDatabase;

    private function createPortalFixtures(): array
    {
        $expedition = Expedition::create([
            'name' => 'Jepara Drop Test Express',
            'domain_slug' => 'jepara-drop-portal-test',
            'is_active' => true,
        ]);

        $mainWarehouse = Warehouse::create([
            'expedition_id' => $expedition->id,
            'name' => 'Gudang Utama Jepara',
            'city' => 'Jepara',
        ]);

        $dropJakarta = Warehouse::create([
            'expedition_id' => $expedition->id,
            'name' => 'Gudang Drop Jakarta',
            'city' => 'Jakarta',
        ]);

        $dropBandung = Warehouse::create([
            'expedition_id' => $expedition->id,
            'name' => 'Gudang Drop Bandung',
            'city' => 'Bandung',
        ]);

        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Sentra Ukiran',
            'owner_name' => 'Pak Joko',
            'phone' => '08123456000',
            'address' => 'Jepara',
        ]);

        $driver = Driver::create([
            'expedition_id' => $expedition->id,
            'name' => 'Supir Lintas Budi',
            'vehicle_name' => 'CDDL Box K 9988 AA',
            'phone_number' => '081300009999',
        ]);

        $adminUser = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
            'warehouse_id' => null,
        ]);

        $mainStaff = User::factory()->create([
            'role' => 'GUDANG',
            'expedition_id' => $expedition->id,
            'warehouse_id' => $mainWarehouse->id,
        ]);

        $jakartaStaff = User::factory()->create([
            'role' => 'GUDANG',
            'expedition_id' => $expedition->id,
            'warehouse_id' => $dropJakarta->id,
        ]);

        $bandungStaff = User::factory()->create([
            'role' => 'GUDANG',
            'expedition_id' => $expedition->id,
            'warehouse_id' => $dropBandung->id,
        ]);

        return compact(
            'expedition',
            'mainWarehouse',
            'dropJakarta',
            'dropBandung',
            'sender',
            'driver',
            'adminUser',
            'mainStaff',
            'jakartaStaff',
            'bandungStaff'
        );
    }

    private function createShipment(
        Expedition $expedition,
        Sender $sender,
        string $trackingNumber,
        ?int $warehouseId,
        string $status,
        string $koliStatus,
        array $overrides = []
    ): Shipment {
        $shipment = Shipment::create(array_merge([
            'expedition_id' => $expedition->id,
            'tracking_number' => $trackingNumber,
            'sender_id' => $sender->id,
            'recipient_name' => 'Andi Wijaya',
            'recipient_phone' => '085611223344',
            'recipient_address' => 'Jl. Sudirman No. 5',
            'destination_province' => ['name' => 'DKI Jakarta'],
            'destination_city' => ['name' => 'Jakarta Selatan'],
            'destination_district' => ['name' => 'Tebet'],
            'current_warehouse_id' => $warehouseId,
            'current_status' => $status,
        ], $overrides));

        Koli::create([
            'shipment_id' => $shipment->id,
            'koli_number' => 1,
            'total_koli' => 1,
            'barcode_id' => "{$trackingNumber}-K1",
            'description' => 'Kursi Jati',
            'physical_status' => $koliStatus,
        ]);

        return $shipment->load('kolis');
    }

    public function test_warehouse_types_auto_assign_and_can_be_managed_per_expedition(): void
    {
        $f = $this->createPortalFixtures();

        $this->assertSame(Warehouse::TYPE_MAIN, $f['mainWarehouse']->type);
        $this->assertSame(Warehouse::TYPE_DROP, $f['dropJakarta']->type);
        $this->assertSame(Warehouse::TYPE_DROP, $f['dropBandung']->type);
        $this->assertSame($f['mainWarehouse']->id, Warehouse::mainWarehouseIdFor($f['expedition']->id));

        // Promoting dropJakarta to MAIN demotes previous MAIN warehouse in same expedition
        $this->actingAs($f['adminUser'])
            ->put(route('settings.warehouses.update', $f['dropJakarta']->id), [
                'name' => $f['dropJakarta']->name,
                'type' => Warehouse::TYPE_MAIN,
                'city' => $f['dropJakarta']->city,
            ])
            ->assertRedirect();

        $this->assertSame(Warehouse::TYPE_DROP, $f['mainWarehouse']->fresh()->type);
        $this->assertSame(Warehouse::TYPE_MAIN, $f['dropJakarta']->fresh()->type);
        $this->assertSame($f['dropJakarta']->id, Warehouse::mainWarehouseIdFor($f['expedition']->id));
    }

    public function test_warehouse_staff_login_and_portal_redirects_separate_main_and_drop_users(): void
    {
        $f = $this->createPortalFixtures();

        $this->post('/login', [
            'email' => $f['jakartaStaff']->email,
            'password' => 'password',
        ])->assertRedirect(route('inbound.drop', absolute: false));

        $this->actingAs($f['jakartaStaff'])
            ->get('/inbound')
            ->assertRedirect(route('inbound.drop'));

        $this->actingAs($f['jakartaStaff'])
            ->get('/gudang-drop')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('InboundDrop')
                ->where('activeWarehouse.id', $f['dropJakarta']->id)
            );

        auth()->logout();

        $this->post('/login', [
            'email' => $f['mainStaff']->email,
            'password' => 'password',
        ])->assertRedirect(route('inbound', absolute: false));

        $this->actingAs($f['mainStaff'])
            ->get('/gudang-drop')
            ->assertRedirect(route('inbound'));

        $this->actingAs($f['mainStaff'])
            ->get('/inbound')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Inbound'));

        // Operational admin can open both portals
        $this->actingAs($f['adminUser'])
            ->get('/inbound')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Inbound'));

        $this->actingAs($f['adminUser'])
            ->get('/gudang-drop')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('InboundDrop'));
    }

    public function test_main_inbound_excludes_customer_deliveries_and_drop_warehouse_transits(): void
    {
        $f = $this->createPortalFixtures();

        // Pickup / drop-off entering main warehouse -> MUST appear
        $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-MAIN-IN-1',
            null,
            'Diterima',
            Koli::STATUS_DI_ANGKUT
        );

        // Out for customer delivery -> MUST NOT appear in main inbound
        $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-CUST-TRANSIT-1',
            $f['mainWarehouse']->id,
            'Dalam Perjalanan',
            Koli::STATUS_DALAM_PERJALANAN
        );

        // In transit to drop warehouse -> MUST NOT appear in main inbound
        $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-DROP-TRANSIT-1',
            $f['mainWarehouse']->id,
            'Dalam Perjalanan ke Gudang',
            Koli::STATUS_DALAM_PERJALANAN
        );

        $this->actingAs($f['mainStaff'])
            ->get('/inbound')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inbound')
                ->has('shipments', 1)
                ->where('shipments.0.tracking_number', 'JC-MAIN-IN-1')
            );
    }

    public function test_drop_portal_shows_incoming_manifests_from_main_or_other_drop_and_local_stock(): void
    {
        $f = $this->createPortalFixtures();

        // Incoming from main warehouse to Jakarta drop
        $fromMain = $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-TO-JKT-1',
            $f['mainWarehouse']->id,
            'Dalam Perjalanan ke Gudang',
            Koli::STATUS_DALAM_PERJALANAN
        );

        $manifestFromMain = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driver']->id,
            'magic_link_token' => 'TOKEN_MAIN_TO_JKT',
            'status' => 'IN_TRANSIT',
            'origin_warehouse_id' => $f['mainWarehouse']->id,
            'destination_warehouse_id' => $f['dropJakarta']->id,
        ]);
        $manifestFromMain->kolis()->attach($fromMain->kolis->pluck('id')->all());

        // Relay incoming from Bandung drop to Jakarta drop
        $fromBandung = $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-TO-JKT-2',
            $f['dropBandung']->id,
            'Dalam Perjalanan ke Gudang',
            Koli::STATUS_DALAM_PERJALANAN
        );

        $manifestFromBandung = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driver']->id,
            'magic_link_token' => 'TOKEN_BDG_TO_JKT',
            'status' => 'IN_TRANSIT',
            'origin_warehouse_id' => $f['dropBandung']->id,
            'destination_warehouse_id' => $f['dropJakarta']->id,
        ]);
        $manifestFromBandung->kolis()->attach($fromBandung->kolis->pluck('id')->all());

        // Manifest heading to Bandung must NOT show up for Jakarta staff
        $toBandung = $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-TO-BDG-1',
            $f['mainWarehouse']->id,
            'Dalam Perjalanan ke Gudang',
            Koli::STATUS_DALAM_PERJALANAN
        );
        $manifestToBandung = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driver']->id,
            'magic_link_token' => 'TOKEN_MAIN_TO_BDG',
            'status' => 'IN_TRANSIT',
            'origin_warehouse_id' => $f['mainWarehouse']->id,
            'destination_warehouse_id' => $f['dropBandung']->id,
        ]);
        $manifestToBandung->kolis()->attach($toBandung->kolis->pluck('id')->all());

        // Stock already in Jakarta drop
        $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-JKT-STOCK-1',
            $f['dropJakarta']->id,
            'Di Gudang',
            Koli::STATUS_DI_GUDANG
        );

        $this->actingAs($f['jakartaStaff'])
            ->get('/gudang-drop')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('InboundDrop')
                ->has('incomingManifests', 2)
                ->has('stockShipments', 1)
                ->where('stockShipments.0.tracking_number', 'JC-JKT-STOCK-1')
            );
    }

    public function test_drop_staff_can_complete_self_pickup_with_pod_and_cod_payment(): void
    {
        Storage::fake('public');
        $f = $this->createPortalFixtures();

        $shipment = $this->createShipment(
            $f['expedition'],
            $f['sender'],
            'JC-SELF-PICKUP-1',
            $f['dropJakarta']->id,
            'Di Gudang',
            Koli::STATUS_DI_GUDANG,
            [
                'payment_type' => 'COD',
                'goods_value' => 500000,
                'freight_fee' => 75000,
                'total_cod' => 575000,
                'payment_status' => Shipment::PAYMENT_UNPAID,
                'freight_payer' => Shipment::FREIGHT_PAYER_RECIPIENT,
                'freight_status' => Shipment::FREIGHT_UNPAID,
            ]
        );

        // Staff at another drop warehouse cannot hand over Jakarta's stock
        $this->actingAs($f['bandungStaff'])
            ->postJson(route('inbound.drop.self_pickup'), [
                'shipment_id' => $shipment->id,
                'received_by_name' => 'Andi Wijaya',
                'pod_photo' => UploadedFile::fake()->image('pod.jpg'),
                'payment_method' => 'CASH_OFFICE',
            ])
            ->assertForbidden();

        // Jakarta drop staff completes self-pickup
        $this->actingAs($f['jakartaStaff'])
            ->postJson(route('inbound.drop.self_pickup'), [
                'shipment_id' => $shipment->id,
                'received_by_name' => 'Andi Wijaya (Ambil Sendiri)',
                'pod_photo' => UploadedFile::fake()->image('pod.jpg'),
                'payment_method' => 'CASH_OFFICE',
                'payment_notes' => 'Dibayar tunai di kasir Gudang Jakarta',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $shipment->refresh();

        $this->assertSame('Selesai', $shipment->current_status);
        $this->assertSame('Andi Wijaya (Ambil Sendiri)', $shipment->received_by_name);
        $this->assertNotNull($shipment->pod_photo_path);
        Storage::disk('public')->assertExists($shipment->pod_photo_path);
        $this->assertSame('CASH_OFFICE', $shipment->payment_method);
        $this->assertSame(Shipment::PAYMENT_PENDING_VERIFICATION, $shipment->payment_status);
        $this->assertSame('CASH_OFFICE', $shipment->freight_payment_method);
        $this->assertSame(Shipment::FREIGHT_PENDING_VERIFICATION, $shipment->freight_status);
        $this->assertSame($f['jakartaStaff']->id, $shipment->driver_collected_by);
        $this->assertSame(
            1,
            Koli::where('shipment_id', $shipment->id)
                ->where('physical_status', Koli::STATUS_TERKIRIM)
                ->count()
        );
    }
}
