<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\PushToken;
use App\Models\Sender;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FcmPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function generateTestServiceAccountJson(string $projectId = 'cargo-test-project'): string
    {
        $res = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($res, $privateKey);

        return (string) json_encode([
            'type' => 'service_account',
            'project_id' => $projectId,
            'client_email' => 'firebase-adminsdk@'.$projectId.'.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ]);
    }

    public function test_authenticated_user_can_register_and_remove_push_token(): void
    {
        $expedition = Expedition::create([
            'name' => 'Jepara Cargo',
            'domain_slug' => 'jepara-cargo',
            'is_active' => true,
        ]);

        $userA = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);
        $userB = User::factory()->create([
            'role' => 'DRIVER_PICKUP',
            'expedition_id' => $expedition->id,
        ]);

        $this->actingAs($userA)->postJson(route('push-tokens.store'), [
            'token' => 'fcm-device-token-123',
            'platform' => 'android',
            'device_name' => 'Samsung A55',
        ])->assertOk();

        $this->assertDatabaseHas('push_tokens', [
            'token' => 'fcm-device-token-123',
            'user_id' => $userA->id,
            'platform' => 'android',
        ]);

        // Token yang sama dari perangkat yang berganti user harus dipindah kepemilikannya
        $this->actingAs($userB)->postJson(route('push-tokens.store'), [
            'token' => 'fcm-device-token-123',
            'platform' => 'android',
            'device_name' => 'Samsung A55',
        ])->assertOk();

        $this->assertDatabaseHas('push_tokens', [
            'token' => 'fcm-device-token-123',
            'user_id' => $userB->id,
        ]);
        $this->assertSame(1, PushToken::where('token', 'fcm-device-token-123')->count());

        $this->actingAs($userB)->deleteJson(route('push-tokens.destroy'), [
            'token' => 'fcm-device-token-123',
        ])->assertOk();

        $this->assertDatabaseMissing('push_tokens', [
            'token' => 'fcm-device-token-123',
        ]);
    }

    public function test_super_admin_can_upload_fcm_service_account_and_save_web_config(): void
    {
        $expedition = Expedition::create([
            'name' => 'Ekspedisi Satu',
            'domain_slug' => 'eks-satu',
            'is_active' => true,
        ]);
        $tenantAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $saJson = $this->generateTestServiceAccountJson('cargo-6400b');
        $file = UploadedFile::fake()->createWithContent('cargo-sa.json', $saJson);

        $this->actingAs($tenantAdmin)
            ->post(route('settings.fcm.update'), ['fcm_project_id' => 'cargo-6400b'])
            ->assertForbidden();

        $this->actingAs($superAdmin)->post(route('settings.fcm.update'), [
            'fcm_service_account_file' => $file,
            'fcm_api_key' => 'AIzaTestKey',
            'fcm_auth_domain' => 'cargo-6400b.firebaseapp.com',
            'fcm_storage_bucket' => 'cargo-6400b.firebasestorage.app',
            'fcm_messaging_sender_id' => '263022844469',
            'fcm_app_id' => '1:263022844469:web:abc',
            'fcm_vapid_key' => 'BE2RTestVapidKey',
        ])->assertRedirect();

        $this->assertDatabaseHas('settings', [
            'key' => 'fcm_project_id',
            'value' => 'cargo-6400b',
            'expedition_id' => null,
        ]);

        $webCfg = app(FcmService::class)->getWebConfig();
        $this->assertTrue($webCfg['enabled']);
        $this->assertSame('cargo-6400b', $webCfg['project_id']);
        $this->assertSame('BE2RTestVapidKey', $webCfg['vapid_key']);
    }

    public function test_fcm_service_sends_notification_and_cleans_up_unregistered_tokens(): void
    {
        Cache::flush();
        $saJson = $this->generateTestServiceAccountJson('cargo-live');

        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'fcm_service_account_json', 'expedition_id' => null],
            ['value' => $saJson]
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'fcm_project_id', 'expedition_id' => null],
            ['value' => 'cargo-live']
        );

        $user = User::factory()->create(['role' => 'ADMIN']);
        PushToken::create([
            'user_id' => $user->id,
            'token' => 'valid-token-1',
            'platform' => 'android',
        ]);
        PushToken::create([
            'user_id' => $user->id,
            'token' => 'expired-token-2',
            'platform' => 'web',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.mock-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/cargo-live/messages:send' => function ($request) {
                $token = $request->data()['message']['token'] ?? '';
                if ($token === 'expired-token-2') {
                    return Http::response(['error' => ['status' => 'NOT_FOUND', 'message' => 'UNREGISTERED']], 404);
                }

                return Http::response(['name' => 'projects/cargo-live/messages/123'], 200);
            },
        ]);

        $result = app(FcmService::class)->sendToUsers(
            [$user->id],
            'Tes Judul',
            'Isi Notifikasi',
            ['url' => '/dashboard', 'type' => 'test']
        );

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $result['failed']);
        $this->assertDatabaseHas('push_tokens', ['token' => 'valid-token-1']);
        $this->assertDatabaseMissing('push_tokens', ['token' => 'expired-token-2']);
    }

    public function test_pickup_assign_dispatches_fcm_push_to_driver(): void
    {
        Cache::flush();
        $saJson = $this->generateTestServiceAccountJson('cargo-pickup');

        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'fcm_service_account_json', 'expedition_id' => null],
            ['value' => $saJson]
        );
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            ['key' => 'fcm_project_id', 'expedition_id' => null],
            ['value' => 'cargo-pickup']
        );

        $expedition = Expedition::create([
            'name' => 'Jepara Cargo',
            'domain_slug' => 'jc-push',
            'is_active' => true,
        ]);

        $admin = User::factory()->create(['role' => 'ADMIN', 'expedition_id' => $expedition->id]);
        $driverUser = User::factory()->create(['role' => 'DRIVER_PICKUP', 'expedition_id' => $expedition->id]);
        $driver = Driver::create([
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
            'name' => 'Pak Joko',
            'vehicle_name' => 'Grand Max',
            'phone_number' => '08123456789',
        ]);

        PushToken::create([
            'user_id' => $driverUser->id,
            'expedition_id' => $expedition->id,
            'token' => 'driver-android-fcm-token',
            'platform' => 'android',
        ]);

        $sender = Sender::create([
            'expedition_id' => $expedition->id,
            'business_name' => 'Jati Jaya',
            'phone' => '0811111',
        ]);
        $shipment = Shipment::create([
            'expedition_id' => $expedition->id,
            'tracking_number' => 'JPR-9999',
            'sender_id' => $sender->id,
            'recipient_name' => 'Ani',
            'recipient_phone' => '0822222',
            'recipient_address' => 'Jl. Mawar',
            'destination_province' => ['name' => 'JAWA TIMUR'],
            'destination_city' => ['name' => 'SURABAYA'],
            'destination_district' => ['name' => 'GUBENG'],
        ]);
        $koli = Koli::create([
            'shipment_id' => $shipment->id,
            'koli_number' => 1,
            'total_koli' => 1,
            'barcode_id' => 'JPR-9999-ABC',
            'description' => '1 Meja',
            'physical_status' => Koli::STATUS_MENUNGGU_PICKUP,
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.mock'], 200),
            'https://fcm.googleapis.com/v1/projects/cargo-pickup/messages:send' => Http::response(['name' => 'msg/1'], 200),
        ]);

        $this->actingAs($admin)->post(route('pickup.assign'), [
            'driver_id' => $driver->id,
            'shipment_ids' => [$shipment->id],
            'koli_ids' => [$koli->id],
        ])->assertRedirect();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'fcm.googleapis.com')
                && ($request->data()['message']['token'] ?? '') === 'driver-android-fcm-token'
                && ($request->data()['message']['notification']['title'] ?? '') === 'Tugas Penjemputan Baru';
        });
    }
}
