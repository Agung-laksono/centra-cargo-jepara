<?php

namespace Tests\Feature;

use App\Events\ShipmentCreated;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Recipient;
use App\Models\Sender;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ShipmentInputAndAutofillTest extends TestCase
{
    use RefreshDatabase;

    private function createExpeditionSetup(string $slug = 'cargo-satu', string $receiptCode = 'JPR'): array
    {
        $expedition = Expedition::create([
            'name' => 'Ekspedisi '.ucfirst($slug),
            'domain_slug' => $slug,
            'receipt_code' => $receiptCode,
            'is_active' => true,
        ]);

        $warehouse = Warehouse::create([
            'expedition_id' => $expedition->id,
            'name' => 'Gudang Jepara',
            'city' => 'Jepara',
            'address' => 'Jl. Raya Tahunan',
            'phone' => '0811111111',
        ]);

        $user = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
            'warehouse_id' => $warehouse->id,
        ]);

        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Jati Berkah Furniture',
            'owner_name' => 'H. Ahmad',
            'phone' => '081234567890',
            'province' => 'JAWA TENGAH',
            'city' => 'KABUPATEN JEPARA',
            'district' => 'TAHUNAN',
            'address' => 'Jl. Soekarno Hatta Km 4',
        ]);

        return compact('expedition', 'warehouse', 'user', 'sender');
    }

    public function test_drop_off_shipment_persists_pickup_type_warehouse_and_is_excluded_from_pickup_page(): void
    {
        Event::fake([ShipmentCreated::class]);
        ['user' => $user, 'sender' => $sender, 'warehouse' => $warehouse] = $this->createExpeditionSetup();

        $response = $this->actingAs($user)->post(route('shipments.store'), [
            'sender_id' => $sender->id,
            'metode_pickup' => 'DROP_OFF',
            'recipient_name' => 'Bpk. Andi',
            'recipient_phone' => '081299887766',
            'destination_province' => ['id' => '31', 'name' => 'DKI JAKARTA'],
            'destination_city' => ['id' => '3174', 'name' => 'KOTA JAKARTA SELATAN'],
            'destination_district' => ['id' => '317403', 'name' => 'MAMPANG PRAPATAN'],
            'destination_village' => 'KEMANG',
            'recipient_address' => 'Jl. Kemang Raya No. 10',
            'payment_type' => 'PREPAID',
            'goods_value' => 500000, // Harus dipaksa 0 karena PREPAID
            'freight_fee' => 350000,
            'items' => [
                ['name' => 'Lemari 2 Pintu', 'unit' => 'Unit', 'qty' => 1, 'koli_per_item' => 2],
            ],
        ]);

        $response->assertRedirect(route('buat-resi'));

        $shipment = Shipment::withoutGlobalScope('expedition')->firstOrFail();
        $this->assertSame('Diantar Pengirim', $shipment->pickup_type);
        $this->assertSame($warehouse->id, $shipment->current_warehouse_id);
        $this->assertSame('MENUNGGU_BARANG', $shipment->current_status);
        $this->assertEquals(0, (float) $shipment->goods_value);
        $this->assertEquals(0, (float) $shipment->total_cod);
        $this->assertEquals(350000, (float) $shipment->freight_fee);

        $this->assertCount(2, $shipment->kolis);
        $this->assertTrue($shipment->kolis->every(fn (Koli $koli) => $koli->physical_status === Koli::STATUS_MENUNGGU_DROPOFF));

        Event::assertDispatched(ShipmentCreated::class, function (ShipmentCreated $event) {
            return $event->senderName === 'Jati Berkah Furniture';
        });

        // Pastikan resi DROP_OFF tidak masuk ke halaman tugas penjemputan (/pickup)
        $this->actingAs($user)
            ->get('/pickup')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Penjemputan')
                ->has('pickupList', 0)
            );
    }

    public function test_cod_pickup_shipment_calculates_total_cod_and_prints_total_cod_on_label(): void
    {
        Event::fake([ShipmentCreated::class]);
        ['user' => $user, 'sender' => $sender] = $this->createExpeditionSetup();

        $this->actingAs($user)->post(route('shipments.store'), [
            'sender_id' => $sender->id,
            'metode_pickup' => 'PICKUP',
            'recipient_name' => 'Ibu Sari',
            'recipient_phone' => '085611223344',
            'destination_province' => ['id' => '35', 'name' => 'JAWA TIMUR'],
            'destination_city' => ['id' => '3578', 'name' => 'KOTA SURABAYA'],
            'destination_district' => ['id' => '357806', 'name' => 'GUBENG'],
            'recipient_address' => 'Jl. Airlangga No. 5',
            'payment_type' => 'COD',
            'freight_payer' => 'RECIPIENT',
            'goods_value' => 2000000,
            'freight_fee' => 450000,
            'items' => [
                ['name' => 'Meja Makan', 'unit' => 'Set', 'qty' => 1, 'koli_per_item' => 3],
            ],
        ])->assertRedirect(route('buat-resi'));

        $shipment = Shipment::withoutGlobalScope('expedition')->firstOrFail();
        $this->assertSame('Minta Dijemput Armada', $shipment->pickup_type);
        $this->assertSame('RECIPIENT', $shipment->freight_payer);
        $this->assertEquals(2450000, (float) $shipment->total_cod);
        $this->assertSame(Koli::STATUS_MENUNGGU_PICKUP, $shipment->kolis->first()->physical_status);

        $this->get(route('shipments.print', $shipment->tracking_number))
            ->assertOk()
            ->assertSee('TAGIHAN COD: RP 2.450.000');
    }

    public function test_cargo_api_store_shipment_saves_pickup_type_and_expedition(): void
    {
        Event::fake([ShipmentCreated::class]);
        ['expedition' => $expedition, 'sender' => $sender] = $this->createExpeditionSetup('cargo-api', 'API');

        $response = $this->postJson('/api/cargo/shipments', [
            'sender_id' => $sender->id,
            'metode_pickup' => 'DROP_OFF',
            'recipient_name' => 'Pak Joko',
            'recipient_phone' => '081344556677',
            'destination_province' => ['name' => 'JAWA BARAT'],
            'destination_city' => ['name' => 'KOTA BANDUNG'],
            'destination_district' => ['name' => 'COBLONG'],
            'recipient_address' => 'Jl. Dago No. 8',
            'payment_type' => 'COD',
            'goods_value' => 1000000,
            'freight_fee' => 250000,
            'items' => [
                ['name' => 'Nakas Jati', 'qty' => 2, 'koli_per_item' => 2],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.pickup_type', 'Diantar Pengirim')
            ->assertJsonPath('data.expedition_id', $expedition->id);

        $shipment = Shipment::withoutGlobalScope('expedition')->firstOrFail();
        $this->assertStringStartsWith('API-', $shipment->tracking_number);
        $this->assertSame('SENDER', $shipment->freight_payer);
        $this->assertEquals(1000000, (float) $shipment->total_cod);
    }

    public function test_sender_store_persists_full_address_and_flashes_created_sender(): void
    {
        ['user' => $user] = $this->createExpeditionSetup();

        $response = $this->actingAs($user)->post(route('senders.store'), [
            'business_name' => 'Mebel Karya Jaya',
            'owner_name' => 'Pak Slamet',
            'phone' => '081277778888',
            'address' => 'Jl. Pemuda No. 99 RT 03 RW 02',
            'province' => 'JAWA TENGAH',
            'city' => 'KABUPATEN JEPARA',
            'district' => 'MLONGGO',
            'village' => 'SURODADI',
            'maps_url' => 'https://maps.app.goo.gl/contoh',
        ]);

        $response->assertSessionHas('created_sender', function (array $created) {
            return $created['business_name'] === 'Mebel Karya Jaya' && $created['phone'] === '081277778888';
        });

        $this->assertDatabaseHas('senders', [
            'business_name' => 'Mebel Karya Jaya',
            'address' => 'Jl. Pemuda No. 99 RT 03 RW 02',
            'province' => 'JAWA TENGAH',
            'city' => 'KABUPATEN JEPARA',
            'district' => 'MLONGGO',
            'village' => 'SURODADI',
            'maps_url' => 'https://maps.app.goo.gl/contoh',
        ]);
    }

    public function test_units_can_have_same_name_across_different_expeditions_and_suggested_items_are_scoped(): void
    {
        $setupA = $this->createExpeditionSetup('ekspedisi-a', 'EKA');
        $setupB = $this->createExpeditionSetup('ekspedisi-b', 'EKB');

        $this->actingAs($setupA['user'])->postJson('/api/units', ['name' => 'Karung'])->assertOk();
        $this->actingAs($setupB['user'])->postJson('/api/units', ['name' => 'Karung'])->assertOk();

        $this->assertSame(2, Unit::withoutGlobalScope('expedition')->where('name', 'Karung')->count());

        $shipmentA = Shipment::create([
            'expedition_id' => $setupA['expedition']->id,
            'tracking_number' => 'EKA-1111',
            'sender_id' => $setupA['sender']->id,
            'recipient_name' => 'Rina',
            'recipient_phone' => '0811',
            'recipient_address' => 'Jl. A',
            'destination_province' => ['name' => 'JATENG'],
            'destination_city' => ['name' => 'SEMARANG'],
            'destination_district' => ['name' => 'TEMBALANG'],
        ]);
        ShipmentItem::create([
            'shipment_id' => $shipmentA->id,
            'name' => 'Kursi Eksklusif A',
            'unit' => 'Pcs',
            'qty' => 1,
            'koli_per_item' => 1,
        ]);

        $shipmentB = Shipment::create([
            'expedition_id' => $setupB['expedition']->id,
            'tracking_number' => 'EKB-2222',
            'sender_id' => $setupB['sender']->id,
            'recipient_name' => 'Dina',
            'recipient_phone' => '0822',
            'recipient_address' => 'Jl. B',
            'destination_province' => ['name' => 'JATIM'],
            'destination_city' => ['name' => 'SURABAYA'],
            'destination_district' => ['name' => 'GUBENG'],
        ]);
        ShipmentItem::create([
            'shipment_id' => $shipmentB->id,
            'name' => 'Lemari Rahasia B',
            'unit' => 'Unit',
            'qty' => 1,
            'koli_per_item' => 2,
        ]);

        $this->actingAs($setupA['user'])
            ->get(route('buat-resi'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('BuatResi')
                ->where('suggestedItems', ['Kursi Eksklusif A'])
            );
    }

    public function test_parse_message_requires_configured_ai_api_key(): void
    {
        ['user' => $user] = $this->createExpeditionSetup();
        config(['services.ai.api_key' => '']);

        $response = $this->actingAs($user)->postJson(route('api.resi.parse-message'), [
            'message' => 'Kirim ke Pak Budi 081234567890 Surabaya',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('status', 'error');
        $this->assertStringContainsString('API Key AI', $response->json('message'));
    }

    public function test_parse_message_uses_openai_compatible_ai_resolves_wilayah_and_caches_result(): void
    {
        ['user' => $user] = $this->createExpeditionSetup();

        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_adapter', 'expedition_id' => null],
            ['value' => 'openai_compatible']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_preset', 'expedition_id' => null],
            ['value' => 'deepseek']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_base_url', 'expedition_id' => null],
            ['value' => 'https://api.deepseek.com/v1']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_api_key', 'expedition_id' => null],
            ['value' => 'sk-test-deepseek']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_model', 'expedition_id' => null],
            ['value' => 'deepseek-chat']
        );

        Cache::flush();

        Http::fake([
            'https://api.deepseek.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'recipient_name' => 'bpk. budi santoso',
                                'recipient_phone' => '+62 812-3344-5566',
                                'street_address' => 'Jl. Kemang Timur No. 15 RT 02 RW 04',
                                'village' => 'Bangka',
                                'district' => 'Mampang Prapatan',
                                'city' => 'Kota Jakarta Selatan',
                                'province' => 'DKI Jakarta',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $waMessage = 'Mas tolong kirim ke pak budi santoso 081233445566 di jl kemang timur no 15 rt 02 rw 04 bangka mampang prapatan jaksel';

        $first = $this->actingAs($user)->postJson(route('api.resi.parse-message'), [
            'message' => $waMessage,
        ]);

        $first->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.recipient.name', 'Bpk. Budi Santoso')
            ->assertJsonPath('data.recipient.phone', '081233445566')
            ->assertJsonPath('data.recipient.address', 'Jl. Kemang Timur No. 15 RT 02 RW 04')
            ->assertJsonPath('data.wilayah.confidence', 'exact')
            ->assertJsonPath('data.wilayah.province.name', 'DKI JAKARTA')
            ->assertJsonPath('data.wilayah.city.name', 'KOTA JAKARTA SELATAN')
            ->assertJsonPath('data.wilayah.district.name', 'MAMPANG PRAPATAN')
            ->assertJsonPath('data.wilayah.village', 'BANGKA')
            ->assertJsonPath('data.meta.cached', false);

        // Panggilan kedua dengan pesan sama persis harus menggunakan cache (0 token tambahan)
        $second = $this->actingAs($user)->postJson(route('api.resi.parse-message'), [
            'message' => $waMessage,
        ]);
        $second->assertOk()->assertJsonPath('data.meta.cached', true);
        Http::assertSentCount(1);
    }

    public function test_parse_message_supports_gemini_and_anthropic_adapters(): void
    {
        ['user' => $user] = $this->createExpeditionSetup();
        Cache::flush();

        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_adapter', 'expedition_id' => null],
            ['value' => 'gemini']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_preset', 'expedition_id' => null],
            ['value' => 'gemini']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_base_url', 'expedition_id' => null],
            ['value' => 'https://generativelanguage.googleapis.com/v1beta']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_api_key', 'expedition_id' => null],
            ['value' => 'gm-test-key']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_model', 'expedition_id' => null],
            ['value' => 'gemini-2.5-flash']
        );

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => '{"recipient_name":"Ibu Rina","recipient_phone":"085299887766","street_address":"Perum Griya Blok C4","village":"","district":"","city":"Surabaya","province":"Jawa Timur"}',
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api.anthropic.com/*' => Http::response([
                'content' => [
                    [
                        'text' => '{"recipient_name":"Pak Agus","recipient_phone":"081311223344","street_address":"Jl. Dago No. 10","village":"","district":"Coblong","city":"Bandung","province":"Jawa Barat"}',
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)->postJson(route('api.resi.parse-message'), [
            'message' => 'Kirim ke bu rina 085299887766 perum griya blok c4 surabaya',
        ])->assertOk()
            ->assertJsonPath('data.wilayah.confidence', 'partial')
            ->assertJsonPath('data.wilayah.city.name', 'KOTA SURABAYA');

        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_adapter', 'expedition_id' => null],
            ['value' => 'anthropic']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_preset', 'expedition_id' => null],
            ['value' => 'anthropic']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_base_url', 'expedition_id' => null],
            ['value' => 'https://api.anthropic.com/v1']
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'ai_model', 'expedition_id' => null],
            ['value' => 'claude-3-5-haiku-latest']
        );

        $this->actingAs($user)->postJson(route('api.resi.parse-message'), [
            'message' => 'Untuk pak agus 081311223344 jl dago no 10 coblong bandung',
        ])->assertOk()
            ->assertJsonPath('data.wilayah.confidence', 'exact')
            ->assertJsonPath('data.wilayah.district.name', 'COBLONG');
    }

    public function test_super_admin_can_save_and_test_ai_integration_while_tenant_admin_is_forbidden(): void
    {
        ['user' => $tenantAdmin] = $this->createExpeditionSetup();
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $payload = [
            'ai_adapter' => 'openai_compatible',
            'ai_preset' => 'qwen',
            'ai_base_url' => 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1',
            'ai_api_key' => 'sk-qwen-secret',
            'ai_model' => 'qwen-plus',
        ];

        $this->actingAs($tenantAdmin)->post(route('settings.ai.update'), $payload)->assertForbidden();
        $this->actingAs($superAdmin)->post(route('settings.ai.update'), $payload)->assertRedirect();

        $this->assertDatabaseHas('settings', [
            'key' => 'ai_preset',
            'value' => 'qwen',
            'expedition_id' => null,
        ]);

        Http::fake([
            'https://dashscope-intl.aliyuncs.com/*' => Http::response([
                'choices' => [['message' => ['content' => '{"ok":true}']]],
            ], 200),
        ]);

        $this->actingAs($superAdmin)
            ->postJson(route('settings.ai.test'), $payload)
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_recipient_search_detects_matching_phone_and_address_within_expedition(): void
    {
        ['expedition' => $exp1, 'user' => $user1, 'sender' => $sender1] = $this->createExpeditionSetup('cargo-satu', 'JPR');
        ['expedition' => $exp2, 'sender' => $sender2] = $this->createExpeditionSetup('cargo-dua', 'KDS');

        $basePayload = [
            'sender_id' => $sender1->id,
            'metode_pickup' => 'DROP_OFF',
            'recipient_name' => 'Bpk. Hendra',
            'recipient_phone' => '0812-3456-7890',
            'destination_province' => ['id' => '31', 'name' => 'DKI JAKARTA'],
            'destination_city' => ['id' => '3174', 'name' => 'KOTA JAKARTA SELATAN'],
            'destination_district' => ['id' => '317403', 'name' => 'MAMPANG PRAPATAN'],
            'destination_village' => 'KEMANG',
            'recipient_address' => 'Jl. Sudirman No. 45 RT 02 RW 05',
            'payment_type' => 'COD',
            'freight_payer' => 'SENDER',
            'goods_value' => 1000000,
            'freight_fee' => 250000,
            'items' => [
                ['name' => 'Kursi Tamu', 'unit' => 'Set', 'qty' => 1, 'koli_per_item' => 1],
            ],
        ];

        // Kirim 2x ke alamat & nomor HP yang sama (beda tanda baca sedikit) -> tetap 1 master penerima
        $this->actingAs($user1)->post(route('shipments.store'), $basePayload)->assertRedirect(route('buat-resi'));
        $this->actingAs($user1)->post(route('shipments.store'), array_merge($basePayload, [
            'recipient_phone' => '+6281234567890',
            'recipient_address' => 'Jl Sudirman No 45 RT 02/RW 05',
        ]))->assertRedirect(route('buat-resi'));

        $this->assertSame(1, Recipient::withoutGlobalScope('expedition')->where('expedition_id', $exp1->id)->count());

        // Orang & nomor HP sama tetapi alamat pengiriman BERBEDA -> tersimpan sebagai entri alamat ke-2
        $this->actingAs($user1)->post(route('shipments.store'), array_merge($basePayload, [
            'recipient_address' => 'Perum Griya Indah Blok C4',
        ]))->assertRedirect(route('buat-resi'));

        $this->assertSame(2, Recipient::withoutGlobalScope('expedition')->where('expedition_id', $exp1->id)->count());

        // Ekspedisi lain tidak boleh bocor saat pencarian
        Recipient::withoutGlobalScope('expedition')->create([
            'expedition_id' => $exp2->id,
            'name' => 'Ibu Sinta',
            'phone' => '081234567890',
            'normalized_phone' => '081234567890',
            'address' => 'Jl. Sudirman No. 99',
            'address_hash' => Recipient::computeAddressHash('Jl. Sudirman No. 99'),
            'destination_province' => ['id' => '31', 'name' => 'DKI JAKARTA'],
            'destination_city' => ['id' => '3174', 'name' => 'KOTA JAKARTA SELATAN'],
            'destination_district' => ['id' => '317403', 'name' => 'MAMPANG PRAPATAN'],
            'destination_village' => 'KEMANG',
        ]);

        // Pencarian nomor WA memakai awalan +62 menemukan kedua alamat Bpk. Hendra di ekspedisi sendiri
        $this->actingAs($user1)
            ->getJson(route('api.recipients.search', ['type' => 'phone', 'q' => '+628123456']))
            ->assertOk()
            ->assertJsonCount(2, 'recipients');

        // Pencarian alamat multi-kata hanya mengembalikan alamat yang cocok
        $this->actingAs($user1)
            ->getJson(route('api.recipients.search', ['type' => 'address', 'q' => 'sudirman 45']))
            ->assertOk()
            ->assertJsonCount(1, 'recipients')
            ->assertJsonPath('recipients.0.recipient_address', 'Jl. Sudirman No. 45 RT 02 RW 05');

        // Edit Master Penerima sekali untuk pemakaian berikutnya + proteksi lintas ekspedisi
        $master = Recipient::withoutGlobalScope('expedition')->where('expedition_id', $exp1->id)->firstOrFail();
        $this->actingAs($user1)
            ->putJson(route('recipients.update', $master->id), [
                'recipient_name' => 'Bpk. Hendra Wijaya',
                'recipient_phone' => '081234567890',
                'destination_province' => ['id' => '31', 'name' => 'DKI JAKARTA'],
                'destination_city' => ['id' => '3174', 'name' => 'KOTA JAKARTA SELATAN'],
                'destination_district' => ['id' => '317403', 'name' => 'MAMPANG PRAPATAN'],
                'destination_village' => 'KEMANG',
                'recipient_address' => 'Jl. Sudirman No. 45A (Dekat Masjid)',
                'recipient_maps_url' => 'https://maps.app.goo.gl/tes123',
            ])
            ->assertOk()
            ->assertJsonPath('recipient.recipient_name', 'Bpk. Hendra Wijaya')
            ->assertJsonPath('recipient.recipient_address', 'Jl. Sudirman No. 45A (Dekat Masjid)');

        $otherMaster = Recipient::withoutGlobalScope('expedition')->where('expedition_id', $exp2->id)->firstOrFail();
        $this->actingAs($user1)
            ->putJson(route('recipients.update', $otherMaster->id), [
                'recipient_name' => 'Hack',
                'recipient_phone' => '08120000',
                'destination_province' => ['id' => '31', 'name' => 'DKI JAKARTA'],
                'destination_city' => ['id' => '3174', 'name' => 'KOTA JAKARTA SELATAN'],
                'destination_district' => ['id' => '317403', 'name' => 'MAMPANG PRAPATAN'],
            ])
            ->assertNotFound();
    }
}
