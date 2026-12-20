<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\PaymentSettlement;
use App\Models\Sender;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DriverPortalLogsHistoryFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_portal_endpoints_return_multi_expedition_logs_history_and_cod_finance(): void
    {
        $expA = Expedition::create([
            'name' => 'Ekspedisi Alpha',
            'domain_slug' => 'alpha-portal',
            'partnership_token' => 'EXP-ALP1',
            'is_active' => true,
        ]);
        $expB = Expedition::create([
            'name' => 'Ekspedisi Beta',
            'domain_slug' => 'beta-portal',
            'partnership_token' => 'EXP-BET2',
            'is_active' => true,
        ]);

        // Driver currently has expedition_id = null (e.g., after deactivation)
        $driverUser = User::factory()->create([
            'name' => 'Supir Portal',
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => null,
        ]);
        $verifier = User::factory()->create([
            'name' => 'Kasir Alpha',
            'role' => 'KEUANGAN',
            'expedition_id' => $expA->id,
        ]);

        $driver = Driver::create([
            'name' => 'Supir Portal',
            'phone_number' => '081299887766',
            'kyc_status' => 'VERIFIED',
            'vehicle_name' => 'L300 K 5555 ZZ',
            'user_id' => $driverUser->id,
            'expedition_id' => null,
        ]);

        DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'expedition_id' => $expA->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'INACTIVE',
        ]);
        DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $driverUser->id,
            'expedition_id' => $expB->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'PENDING',
        ]);

        $senderA = Sender::create([
            'expedition_id' => $expA->id,
            'business_name' => 'Mebel Jaya',
            'owner_name' => 'Pak Jaya',
            'phone' => '081200001111',
        ]);

        $shipmentUnsettled = Shipment::create([
            'expedition_id' => $expA->id,
            'sender_id' => $senderA->id,
            'tracking_number' => 'RESI-COD-001',
            'recipient_name' => 'Budi Penerima',
            'recipient_phone' => '081300002222',
            'recipient_address' => 'Jl. Merdeka 1',
            'destination_province' => ['name' => 'DKI Jakarta'],
            'destination_city' => ['name' => 'Jakarta Selatan'],
            'destination_district' => ['name' => 'Kebayoran Baru'],
            'current_status' => 'Selesai',
            'payment_type' => 'COD',
            'total_cod' => 250000,
            'payment_status' => Shipment::PAYMENT_COLLECTED_BY_DRIVER,
            'driver_collected_by' => $driverUser->id,
            'driver_collected_at' => now(),
            'delivered_at' => now(),
        ]);

        $shipmentSettled = Shipment::create([
            'expedition_id' => $expB->id,
            'sender_id' => $senderA->id,
            'tracking_number' => 'RESI-COD-002',
            'recipient_name' => 'Siti Penerima',
            'recipient_phone' => '081300003333',
            'recipient_address' => 'Jl. Sudirman 2',
            'destination_province' => ['name' => 'Jawa Barat'],
            'destination_city' => ['name' => 'Bandung'],
            'destination_district' => ['name' => 'Coblong'],
            'current_status' => 'Selesai',
            'payment_type' => 'COD',
            'total_cod' => 150000,
            'payment_status' => Shipment::PAYMENT_PAID,
            'driver_collected_by' => $driverUser->id,
            'driver_collected_at' => now()->subDay(),
            'delivered_at' => now()->subDay(),
        ]);

        PaymentSettlement::create([
            'expedition_id' => $expB->id,
            'shipment_id' => $shipmentSettled->id,
            'settlement_scope' => 'COD',
            'method' => 'CASH_OFFICE',
            'amount' => 150000,
            'driver_id' => $driver->id,
            'verified_by' => $verifier->id,
            'settled_at' => now()->subHours(2),
        ]);

        $koli1 = Koli::create([
            'shipment_id' => $shipmentUnsettled->id,
            'koli_number' => 1,
            'total_koli' => 1,
            'barcode_id' => 'KOL-001',
            'description' => 'Kursi Jati',
        ]);

        $manifestA = Manifest::create([
            'expedition_id' => $expA->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $driver->id,
            'magic_link_token' => 'MNF-PORTAL-A',
            'status' => 'COMPLETED',
            'vehicle_name' => 'L300 K 5555 ZZ',
        ]);
        $manifestA->kolis()->attach($koli1->id);

        // 1. Activity Logs endpoint
        $logsRes = $this->actingAs($driverUser)
            ->getJson('/api/driver/activity-logs?limit=10')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $logs = $logsRes->json('logs');
        $this->assertGreaterThanOrEqual(4, count($logs));
        $titles = implode(' | ', array_column($logs, 'title'));
        $this->assertStringContainsString('Ekspedisi Alpha Dinonaktifkan', $titles);
        $this->assertStringContainsString('Ekspedisi Beta', $titles);
        $this->assertStringContainsString('RESI-COD-001', $titles);

        // 2. History endpoint
        $this->actingAs($driverUser)
            ->getJson('/api/driver/history')
            ->assertOk()
            ->assertJsonPath('summary.total_manifests', 1)
            ->assertJsonPath('summary.completed_manifests', 1)
            ->assertJsonPath('summary.total_kolis', 1)
            ->assertJsonPath('manifests.0.id', $manifestA->id)
            ->assertJsonPath('manifests.0.shipments.0.tracking_number', 'RESI-COD-001');

        // 3. Finance endpoint (COD & Cash Settlements)
        $this->actingAs($driverUser)
            ->getJson('/api/driver/finance')
            ->assertOk()
            ->assertJsonPath('summary.cash_on_hand', 250000)
            ->assertJsonPath('summary.cash_on_hand_count', 1)
            ->assertJsonPath('summary.total_settled', 150000)
            ->assertJsonPath('summary.total_settled_count', 1)
            ->assertJsonPath('unsettled_cod.0.tracking_number', 'RESI-COD-001')
            ->assertJsonPath('settlements.0.tracking_number', 'RESI-COD-002');
    }
}
