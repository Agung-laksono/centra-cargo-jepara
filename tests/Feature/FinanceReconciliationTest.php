<?php

namespace Tests\Feature;

use App\Events\ShipmentCreated;
use App\Events\ShipmentDelivered;
use App\Models\Expedition;
use App\Models\PaymentSettlement;
use App\Models\Sender;
use App\Models\SenderDisbursement;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FinanceReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createContext(): array
    {
        $expedition = Expedition::create([
            'name' => 'Jepara Cargo Express',
            'slug' => 'jce-'.uniqid(),
            'receipt_code' => 'JCE',
            'is_active' => true,
        ]);

        $admin = User::create([
            'name' => 'Admin Cargo',
            'email' => 'admin@jce.test',
            'password' => Hash::make('password'),
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $finance = User::create([
            'name' => 'Staf Keuangan',
            'email' => 'keuangan@jce.test',
            'password' => Hash::make('password'),
            'role' => 'KEUANGAN',
            'expedition_id' => $expedition->id,
        ]);

        $driverUser = User::create([
            'name' => 'Supir Budi',
            'email' => 'budi@jce.test',
            'password' => Hash::make('password'),
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expedition->id,
        ]);

        $gudang = User::create([
            'name' => 'Staff Gudang',
            'email' => 'gudang@jce.test',
            'password' => Hash::make('password'),
            'role' => 'GUDANG',
            'expedition_id' => $expedition->id,
        ]);

        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Toko Jati Indah',
            'owner_name' => 'Pak Haryo',
            'phone' => '081234567890',
            'address' => 'Jepara',
            'bank_name' => 'BCA',
            'bank_account_number' => '123456789',
            'bank_account_name' => 'Haryo Santoso',
        ]);

        return compact('expedition', 'admin', 'finance', 'driverUser', 'gudang', 'sender');
    }

    private function makeShipment(User $actor, Sender $sender, array $overrides = []): Shipment
    {
        Event::fake([ShipmentCreated::class]);
        $service = app(ShipmentCreationService::class);

        return $service->create(array_merge([
            'sender_id' => $sender->id,
            'metode_pickup' => 'PICKUP',
            'recipient_name' => 'Penerima A',
            'recipient_phone' => '081111222233',
            'destination_province' => ['name' => 'JAWA BARAT'],
            'destination_city' => ['name' => 'KOTA BANDUNG'],
            'destination_district' => ['name' => 'COBLONG'],
            'recipient_address' => 'Jl. Merdeka 1',
            'payment_type' => 'COD',
            'freight_payer' => 'SENDER',
            'goods_value' => 1500000,
            'freight_fee' => 250000,
            'items' => [
                ['name' => 'Kursi Tamu', 'unit' => 'Set', 'qty' => 1, 'koli_per_item' => 2],
            ],
        ], $overrides), $actor, 'web');
    }

    public function test_role_access_and_keuangan_login_redirect(): void
    {
        ['finance' => $finance, 'gudang' => $gudang, 'driverUser' => $driverUser] = $this->createContext();

        $this->actingAs($gudang)->get(route('finance.index'))->assertForbidden();
        $this->actingAs($driverUser)->get(route('finance.index'))->assertForbidden();

        $this->actingAs($finance)->get(route('finance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Keuangan'));
    }

    public function test_driver_delivery_records_cash_transfer_or_tempo_without_auto_marking_paid(): void
    {
        Event::fake([ShipmentDelivered::class]);
        ['admin' => $admin, 'driverUser' => $driverUser, 'sender' => $sender] = $this->createContext();

        $sCash = $this->makeShipment($admin, $sender, ['goods_value' => 1000000, 'freight_fee' => 200000]);
        $sTransfer = $this->makeShipment($admin, $sender, ['goods_value' => 2000000, 'freight_fee' => 300000]);
        $sTempo = $this->makeShipment($admin, $sender, ['goods_value' => 500000, 'freight_fee' => 100000]);

        $tinyPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

        $this->actingAs($driverUser)->postJson('/api/driver/sync', [
            'action' => 'selesaikan_antaran',
            'data' => [
                'id' => $sCash->id,
                'payment_method' => 'CASH_DRIVER',
                'fotoBase64' => $tinyPngBase64,
                'recipient_received_by' => 'Pak Anton (Satpam)',
            ],
        ])->assertOk();

        $this->actingAs($driverUser)->postJson('/api/driver/sync', [
            'action' => 'selesaikan_antaran',
            'data' => [
                'id' => $sTransfer->id,
                'payment_method' => 'TRANSFER_BOSS',
                'fotoBase64' => $tinyPngBase64,
                'payment_proof_base64' => $tinyPngBase64,
                'recipient_received_by' => 'Ibu Rina',
            ],
        ])->assertOk();

        $this->actingAs($driverUser)->postJson('/api/driver/sync', [
            'action' => 'selesaikan_antaran',
            'data' => ['id' => $sTempo->id, 'payment_method' => 'TEMPO', 'payment_note' => 'Janji bayar besok'],
        ])->assertOk();

        $sCash->refresh();
        $sTransfer->refresh();
        $sTempo->refresh();

        $this->assertSame(Shipment::PAYMENT_COLLECTED_BY_DRIVER, $sCash->payment_status);
        $this->assertSame($driverUser->id, $sCash->driver_collected_by);
        $this->assertNotNull($sCash->pod_photo_path);
        $this->assertSame('Pak Anton (Satpam)', $sCash->received_by_name);
        $this->assertNotNull($sCash->delivered_at);

        $this->assertSame(Shipment::PAYMENT_PENDING_VERIFICATION, $sTransfer->payment_status);
        $this->assertSame('TRANSFER_BOSS', $sTransfer->payment_method);
        $this->assertNotNull($sTransfer->pod_photo_path);
        $this->assertNotNull($sTransfer->payment_proof_path);

        $this->assertSame(Shipment::PAYMENT_UNPAID, $sTempo->payment_status);
        $this->assertSame('Janji bayar besok', $sTempo->payment_notes);
    }

    public function test_finance_can_verify_driver_settlement_transfer_and_disburse_batch_with_freight_deduction(): void
    {
        Event::fake([ShipmentDelivered::class]);
        ['admin' => $admin, 'finance' => $finance, 'driverUser' => $driverUser, 'sender' => $sender] = $this->createContext();

        $s1 = $this->makeShipment($admin, $sender, ['goods_value' => 1500000, 'freight_fee' => 250000]);
        $s2 = $this->makeShipment($admin, $sender, ['goods_value' => 1000000, 'freight_fee' => 150000]);

        $this->actingAs($driverUser)->postJson('/api/driver/sync', [
            'action' => 'selesaikan_antaran',
            'data' => ['id' => $s1->id, 'payment_method' => 'CASH_DRIVER'],
        ])->assertOk();

        $this->actingAs($driverUser)->postJson('/api/driver/sync', [
            'action' => 'selesaikan_antaran',
            'data' => ['id' => $s2->id, 'payment_method' => 'TRANSFER_BOSS'],
        ])->assertOk();

        // Sebelum COD diverifikasi clear, pencairan tanpa allow_advance ditolak
        $this->actingAs($finance)->post(route('finance.disburse'), [
            'sender_id' => $sender->id,
            'shipment_ids' => [$s1->id],
            'method' => 'TRANSFER',
            'allow_advance' => false,
        ])->assertSessionHasErrors('allow_advance');

        // Verifikasi setoran tunai kurir untuk s1
        $this->actingAs($finance)->post(route('finance.verify-cod'), [
            'shipment_ids' => [$s1->id],
            'method' => 'CASH_DRIVER_SETTLEMENT',
            'notes' => 'Setor tunai ke kas',
        ])->assertRedirect();

        // Verifikasi mutasi transfer ke bos untuk s2
        $this->actingAs($finance)->post(route('finance.verify-cod'), [
            'shipment_ids' => [$s2->id],
            'method' => 'TRANSFER_BOSS',
            'notes' => 'Mutasi BCA masuk',
        ])->assertRedirect();

        $s1->refresh();
        $s2->refresh();
        $this->assertSame(Shipment::PAYMENT_PAID, $s1->payment_status);
        $this->assertSame(Shipment::PAYMENT_PAID, $s2->payment_status);
        $this->assertSame(2, PaymentSettlement::count());

        // Pencairan batch s1 + s2 dengan potong ongkir belum lunas + potongan lain Rp 50.000
        $disburseResponse = $this->actingAs($finance)->post(route('finance.disburse'), [
            'sender_id' => $sender->id,
            'shipment_ids' => [$s1->id, $s2->id],
            'deduct_unpaid_freight' => true,
            'other_adjustment' => 50000,
            'method' => 'TRANSFER',
            'notes' => 'Transfer ke BCA pengirim',
        ]);

        $disburseResponse->assertRedirect();
        $disburseResponse->assertSessionHas('wa_link');
        $disburseResponse->assertSessionHas('print_url');

        $disbursement = SenderDisbursement::firstOrFail();
        // Total goods: 2.500.000 - freight (250.000 + 150.000 = 400.000) - other (50.000) = 2.050.000
        $this->assertEquals(2500000, $disbursement->total_goods_value);
        $this->assertEquals(400000, $disbursement->freight_deduction);
        $this->assertEquals(50000, $disbursement->other_adjustment);
        $this->assertEquals(2050000, $disbursement->net_amount);
        $this->assertFalse($disbursement->is_advance);

        $s1->refresh();
        $s2->refresh();
        $this->assertSame(Shipment::DISBURSEMENT_DISBURSED, $s1->disbursement_status);
        $this->assertSame(Shipment::DISBURSEMENT_DISBURSED, $s2->disbursement_status);
        $this->assertSame(Shipment::FREIGHT_PAID, $s1->freight_status);
        $this->assertSame('DEDUCTED_FROM_COD', $s1->freight_payment_method);

        // Print & Export CSV berjalan normal
        $this->actingAs($finance)
            ->get(route('finance.disbursements.print', $disbursement->id))
            ->assertOk()
            ->assertSee($disbursement->reference_number)
            ->assertSee('Toko Jati Indah');

        $this->actingAs($finance)
            ->get(route('finance.export'))
            ->assertOk();
    }

    public function test_prepaid_shipment_freight_fee_can_be_verified_by_finance(): void
    {
        ['admin' => $admin, 'finance' => $finance, 'sender' => $sender] = $this->createContext();

        $prepaid = $this->makeShipment($admin, $sender, [
            'payment_type' => 'PREPAID',
            'goods_value' => 0,
            'freight_fee' => 450000,
        ]);

        $this->assertSame(Shipment::PAYMENT_NOT_APPLICABLE, $prepaid->payment_status);
        $this->assertSame(Shipment::FREIGHT_UNPAID, $prepaid->freight_status);
        $this->assertSame(Shipment::DISBURSEMENT_NOT_APPLICABLE, $prepaid->disbursement_status);

        $this->actingAs($finance)->post(route('finance.verify-freight'), [
            'shipment_ids' => [$prepaid->id],
            'method' => 'TRANSFER_BOSS',
            'notes' => 'Pengirim transfer ongkir',
        ])->assertRedirect();

        $prepaid->refresh();
        $this->assertSame(Shipment::FREIGHT_PAID, $prepaid->freight_status);
        $this->assertSame('TRANSFER_BOSS', $prepaid->freight_payment_method);
    }
}
