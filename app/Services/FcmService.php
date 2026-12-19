<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\PushToken;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FcmService
{
    /**
     * Mengambil konfigurasi FCM global dari database (fallback file storage & .env).
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        $saved = [];
        try {
            $saved = Setting::withoutGlobalScope('expedition')
                ->whereNull('expedition_id')
                ->whereIn('key', [
                    'fcm_service_account_json',
                    'fcm_project_id',
                    'fcm_api_key',
                    'fcm_auth_domain',
                    'fcm_storage_bucket',
                    'fcm_messaging_sender_id',
                    'fcm_app_id',
                    'fcm_vapid_key',
                ])
                ->pluck('value', 'key')
                ->toArray();
        } catch (\Throwable) {
            $saved = [];
        }

        $serviceAccountJson = trim((string) ($saved['fcm_service_account_json'] ?? ''));
        if ($serviceAccountJson === '') {
            $fallbackPath = storage_path('app/firebase-service-account.json');
            if (file_exists($fallbackPath)) {
                $serviceAccountJson = trim((string) file_get_contents($fallbackPath));
            }
        }

        $decodedSa = $serviceAccountJson !== '' ? json_decode($serviceAccountJson, true) : null;
        $projectId = trim((string) ($saved['fcm_project_id'] ?? ($decodedSa['project_id'] ?? env('FCM_PROJECT_ID', ''))));

        return [
            'service_account_json' => $serviceAccountJson,
            'has_service_account' => is_array($decodedSa) && ! empty($decodedSa['client_email']) && ! empty($decodedSa['private_key']),
            'service_account_email' => is_array($decodedSa) ? trim((string) ($decodedSa['client_email'] ?? '')) : '',
            'service_account_project_id' => is_array($decodedSa) ? trim((string) ($decodedSa['project_id'] ?? '')) : '',
            'project_id' => $projectId,
            'api_key' => trim((string) ($saved['fcm_api_key'] ?? env('FCM_API_KEY', ''))),
            'auth_domain' => trim((string) ($saved['fcm_auth_domain'] ?? env('FCM_AUTH_DOMAIN', ''))),
            'storage_bucket' => trim((string) ($saved['fcm_storage_bucket'] ?? env('FCM_STORAGE_BUCKET', ''))),
            'messaging_sender_id' => trim((string) ($saved['fcm_messaging_sender_id'] ?? env('FCM_MESSAGING_SENDER_ID', ''))),
            'app_id' => trim((string) ($saved['fcm_app_id'] ?? env('FCM_APP_ID', ''))),
            'vapid_key' => trim((string) ($saved['fcm_vapid_key'] ?? env('FCM_VAPID_KEY', ''))),
        ];
    }

    /**
     * Konfigurasi publik Firebase Web SDK untuk dibagikan ke Inertia frontend.
     *
     * @return array<string, mixed>
     */
    public function getWebConfig(): array
    {
        $cfg = $this->getConfig();
        $enabled = $cfg['api_key'] !== ''
            && $cfg['project_id'] !== ''
            && $cfg['messaging_sender_id'] !== ''
            && $cfg['app_id'] !== ''
            && $cfg['vapid_key'] !== '';

        return [
            'enabled' => $enabled,
            'api_key' => $cfg['api_key'],
            'auth_domain' => $cfg['auth_domain'],
            'project_id' => $cfg['project_id'],
            'storage_bucket' => $cfg['storage_bucket'],
            'messaging_sender_id' => $cfg['messaging_sender_id'],
            'app_id' => $cfg['app_id'],
            'vapid_key' => $cfg['vapid_key'],
        ];
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     * @return array{sent: int, failed: int, total: int}
     */
    public function sendToUsers(array $userIds, string $title, string $body, array $data = []): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($cleanIds)) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        $tokens = PushToken::whereIn('user_id', $cleanIds)->get();
        if ($tokens->isEmpty()) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        return $this->sendToTokens($tokens->all(), $title, $body, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sent: int, failed: int, total: int}
     */
    public function sendToExpeditionAdmins(int $expeditionId, string $title, string $body, array $data = []): array
    {
        $userIds = User::withoutGlobalScope('expedition')
            ->where('expedition_id', $expeditionId)
            ->whereIn('role', ['ADMIN', 'STAFF', 'EXPEDITION_ADMIN'])
            ->pluck('id')
            ->all();

        return $this->sendToUsers($userIds, $title, $body, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sent: int, failed: int, total: int}
     */
    public function sendToSuperAdmins(string $title, string $body, array $data = []): array
    {
        $userIds = User::withoutGlobalScope('expedition')
            ->whereNull('expedition_id')
            ->whereIn('role', ['ADMIN', 'SUPER_ADMIN', 'OWNER'])
            ->pluck('id')
            ->all();

        return $this->sendToUsers($userIds, $title, $body, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sent: int, failed: int, total: int}
     */
    public function sendToWarehouseStaff(int $expeditionId, ?int $warehouseId, string $title, string $body, array $data = []): array
    {
        $query = User::withoutGlobalScope('expedition')
            ->where('expedition_id', $expeditionId)
            ->where('role', 'GUDANG');

        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        }

        $userIds = $query->pluck('id')->all();

        return $this->sendToUsers($userIds, $title, $body, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sent: int, failed: int, total: int}
     */
    public function sendToDriver(?Driver $driver, string $title, string $body, array $data = []): array
    {
        if (! $driver || ! $driver->user_id) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        return $this->sendToUsers([$driver->user_id], $title, $body, $data);
    }

    /**
     * @param  array<int, PushToken>  $pushTokens
     * @param  array<string, mixed>  $data
     * @return array{sent: int, failed: int, total: int}
     */
    public function sendToTokens(array $pushTokens, string $title, string $body, array $data = []): array
    {
        if (empty($pushTokens)) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        $config = $this->getConfig();
        if (! $config['has_service_account'] || $config['project_id'] === '') {
            return ['sent' => 0, 'failed' => count($pushTokens), 'total' => count($pushTokens)];
        }

        $accessToken = $this->getAccessToken($config['service_account_json']);
        $endpoint = "https://fcm.googleapis.com/v1/projects/{$config['project_id']}/messages:send";

        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string) $k] = is_scalar($v) ? (string) $v : (json_encode($v) ?: '');
        }
        $stringData['title'] = $title;
        $stringData['body'] = $body;

        $targetUrl = $stringData['url'] ?? '/';
        $sent = 0;
        $failed = 0;

        foreach ($pushTokens as $pushToken) {
            $payload = [
                'message' => [
                    'token' => $pushToken->token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => $stringData,
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'sound' => 'default',
                        ],
                    ],
                    'webpush' => [
                        'notification' => [
                            'title' => $title,
                            'body' => $body,
                            'icon' => '/icon-192.png',
                        ],
                        'fcm_options' => [
                            'link' => $targetUrl,
                        ],
                    ],
                ],
            ];

            try {
                $response = Http::withToken($accessToken)->timeout(10)->post($endpoint, $payload);

                if ($response->successful()) {
                    $sent++;
                    $pushToken->update(['last_used_at' => now()]);
                } else {
                    $failed++;
                    $bodyText = $response->body();
                    if ($response->status() === 404 || str_contains($bodyText, 'UNREGISTERED') || str_contains($bodyText, 'NOT_FOUND')) {
                        $pushToken->delete();
                    } else {
                        Log::warning('FCM send failed: '.$bodyText);
                    }
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('FCM send exception: '.$e->getMessage());
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'total' => count($pushTokens)];
    }

    /**
     * Memvalidasi Service Account JSON dan mencoba mengambil OAuth2 token FCM.
     *
     * @return array{project_id: string, client_email: string}
     */
    public function verifyCredentials(?string $overrideJson = null): array
    {
        $json = trim((string) ($overrideJson ?: $this->getConfig()['service_account_json']));
        if ($json === '') {
            throw new RuntimeException('Service Account JSON Firebase belum diunggah atau diisi.');
        }

        $decoded = json_decode($json, true);
        if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key']) || empty($decoded['project_id'])) {
            throw new RuntimeException('Format Service Account JSON tidak valid (wajib memiliki project_id, client_email, dan private_key).');
        }

        $this->requestFreshOAuthToken($decoded);

        return [
            'project_id' => $decoded['project_id'],
            'client_email' => $decoded['client_email'],
        ];
    }

    protected function getAccessToken(string $serviceAccountJson): string
    {
        $decoded = json_decode($serviceAccountJson, true);
        if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            throw new RuntimeException('Konfigurasi Service Account Firebase tidak valid.');
        }

        $cacheKey = 'fcm_oauth_token_'.sha1($decoded['client_email']);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($decoded) {
            return $this->requestFreshOAuthToken($decoded);
        });
    }

    /**
     * @param  array<string, mixed>  $serviceAccount
     */
    protected function requestFreshOAuthToken(array $serviceAccount): string
    {
        $now = time();
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64UrlEncode((string) json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $signingInput = $header.'.'.$claims;
        $signature = '';
        $privateKey = (string) $serviceAccount['private_key'];

        if (! openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Gagal menandatangani JWT menggunakan private_key Service Account.');
        }

        $jwt = $signingInput.'.'.$this->base64UrlEncode($signature);

        $response = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);

        if (! $response->successful()) {
            $err = $response->json('error_description') ?? $response->json('error') ?? $response->body();
            throw new RuntimeException('Gagal mendapatkan token OAuth2 Google FCM: '.$err);
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Token OAuth2 Google FCM kosong.');
        }

        return $token;
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
