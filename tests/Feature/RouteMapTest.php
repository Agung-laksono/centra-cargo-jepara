<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\Sender;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RouteMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_shipment_creation_supports_optional_recipient_maps_url(): void
    {
        $expedition = Expedition::create(['name' => 'Ekspedisi Tes', 'theme_color' => '#8B5A2B']);
        $admin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);
        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Mebel Jaya',
            'phone' => '08123456789',
        ]);

        $response = $this->actingAs($admin)->post('/shipments', [
            'sender_id' => $sender->id,
            'metode_pickup' => 'PICKUP',
            'recipient_name' => 'Budi Santoso',
            'recipient_phone' => '08129998887',
            'destination_province' => ['id' => '33', 'name' => 'JAWA TENGAH'],
            'destination_city' => ['id' => '3374', 'name' => 'KOTA SEMARANG'],
            'destination_district' => ['id' => '3374010', 'name' => 'MIJEN'],
            'destination_village' => 'JATISARI',
            'recipient_address' => 'Jl. Jatisari No. 12',
            'recipient_maps_url' => 'https://www.google.com/maps/place/Test/@-7.0512345,110.3123456,17z',
            'payment_type' => 'PREPAID',
            'freight_fee' => 150000,
            'items' => [
                ['name' => 'Kursi Jati', 'unit' => 'Pcs', 'qty' => 2, 'koli_per_item' => 2],
            ],
        ]);

        $response->assertRedirect(route('buat-resi'));
        $this->assertDatabaseHas('shipments', [
            'recipient_name' => 'Budi Santoso',
            'recipient_maps_url' => 'https://www.google.com/maps/place/Test/@-7.0512345,110.3123456,17z',
        ]);
    }

    public function test_route_map_resolves_maps_url_and_region_fallback_with_osrm_geometry(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.org/*' => Http::response([
                ['lat' => '-7.0500000', 'lon' => '110.4000000'],
            ], 200),
            'https://router.project-osrm.org/*' => Http::response([
                'routes' => [[
                    'distance' => 12450.5,
                    'duration' => 1120.0,
                    'geometry' => [
                        'coordinates' => [
                            [110.6684, -6.5888],
                            [110.4000, -7.0500],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $expedition = Expedition::create(['name' => 'Ekspedisi Tes', 'theme_color' => '#8B5A2B']);
        $user = User::factory()->create([
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expedition->id,
        ]);
        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Pengrajin Jepara',
            'maps_url' => 'https://maps.google.com/?q=-6.5888,110.6684',
        ]);

        $shipmentFallbackA = Shipment::create([
            'expedition_id' => $expedition->id,
            'tracking_number' => 'RESI-MAP-1',
            'sender_id' => $sender->id,
            'recipient_name' => 'Toko A',
            'recipient_phone' => '0811111',
            'recipient_address' => 'Jl. Raya Mijen 1',
            'destination_province' => 'JAWA TENGAH',
            'destination_city' => 'KOTA SEMARANG',
            'destination_district' => 'MIJEN',
            'destination_village' => 'JATISARI',
            'payment_type' => 'PREPAID',
            'current_status' => 'Dalam Perjalanan',
        ]);

        $shipmentFallbackB = Shipment::create([
            'expedition_id' => $expedition->id,
            'tracking_number' => 'RESI-MAP-2',
            'sender_id' => $sender->id,
            'recipient_name' => 'Toko B',
            'recipient_phone' => '0822222',
            'recipient_address' => 'Jl. Raya Mijen 2',
            'destination_province' => 'JAWA TENGAH',
            'destination_city' => 'KOTA SEMARANG',
            'destination_district' => 'MIJEN',
            'destination_village' => 'JATISARI',
            'payment_type' => 'PREPAID',
            'current_status' => 'Dalam Perjalanan',
        ]);

        $res = $this->actingAs($user)->postJson('/api/driver/route-map', [
            'stops' => [
                [
                    'stopKey' => "pickup-{$sender->id}",
                    'kind' => 'pickup',
                    'entity_id' => $sender->id,
                    'maps_url' => $sender->maps_url,
                ],
                [
                    'stopKey' => "del-{$shipmentFallbackA->id}",
                    'kind' => 'delivery',
                    'entity_id' => $shipmentFallbackA->id,
                    'village' => 'JATISARI',
                    'district' => 'MIJEN',
                    'city' => 'KOTA SEMARANG',
                    'province' => 'JAWA TENGAH',
                ],
                [
                    'stopKey' => "del-{$shipmentFallbackB->id}",
                    'kind' => 'delivery',
                    'entity_id' => $shipmentFallbackB->id,
                    'village' => 'JATISARI',
                    'district' => 'MIJEN',
                    'city' => 'KOTA SEMARANG',
                    'province' => 'JAWA TENGAH',
                ],
            ],
        ]);

        $res->assertOk();
        $stops = $res->json('stops');
        $this->assertCount(3, $stops);

        $this->assertSame('exact', $stops[0]['precision']);
        $this->assertEqualsWithDelta(-6.5888, $stops[0]['lat'], 0.0001);
        $this->assertEqualsWithDelta(110.6684, $stops[0]['lng'], 0.0001);

        // Koordinat hasil ekstrak disimpan ke database sender
        $sender->refresh();
        $this->assertEqualsWithDelta(-6.5888, $sender->latitude, 0.0001);

        // Dua titik fallback di kelurahan yang sama digeser tipis agar tidak saling menumpuk
        $this->assertSame('area', $stops[1]['precision']);
        $this->assertSame('area', $stops[2]['precision']);
        $this->assertNotEquals([$stops[1]['lat'], $stops[1]['lng']], [$stops[2]['lat'], $stops[2]['lng']]);

        // Geometri jalur dari OSRM dikembalikan dalam format [lat, lng]
        $this->assertSame('osrm', $res->json('route.source'));
        $this->assertCount(2, $res->json('route.coordinates'));
        $this->assertEquals([-6.5888, 110.6684], $res->json('route.coordinates.0'));
    }

    public function test_route_map_requires_auth_or_valid_manifest_token(): void
    {
        $this->postJson('/api/driver/route-map', [
            'stops' => [[
                'stopKey' => 'del-1',
                'kind' => 'delivery',
                'city' => 'Semarang',
            ]],
        ])->assertStatus(401);

        $expedition = Expedition::create(['name' => 'Ekspedisi Tes', 'theme_color' => '#8B5A2B']);
        $driver = Driver::create([
            'expedition_id' => $expedition->id,
            'name' => 'Supir Guest',
            'phone_number' => '08123450000',
            'vehicle_name' => 'Grandmax K 9999 XX',
            'kyc_status' => 'VERIFIED',
        ]);
        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'driver_id' => $driver->id,
            'manifest_type' => 'DELIVERY',
            'status' => 'IN_TRANSIT',
            'magic_link_token' => 'valid-token-123',
        ]);

        Http::fake([
            'https://nominatim.openstreetmap.org/*' => Http::response([], 200),
        ]);

        $this->postJson('/api/driver/route-map', [
            'token' => $manifest->magic_link_token,
            'stops' => [[
                'stopKey' => 'del-1',
                'kind' => 'delivery',
                'city' => 'Semarang',
            ]],
        ])->assertOk();
    }
}
