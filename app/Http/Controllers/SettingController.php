<?php

namespace App\Http\Controllers;

use App\Events\TestBroadcastEvent;
use App\Models\Expedition;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AiRecipientParserService;
use App\Services\BackupService;
use App\Services\FcmService;
use App\Services\UpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        // 1. Ambil pengaturan umum Aplikasi (Owner / Global Platform)
        $appKeys = ['app_name', 'app_tagline', 'app_theme', 'app_contact', 'app_description', 'app_apk_url'];
        $appSettings = Setting::withoutGlobalScope('expedition')
            ->whereNull('expedition_id')
            ->whereIn('key', $appKeys)
            ->pluck('value', 'key')->toArray();

        $appData = [
            'name' => $appSettings['app_name'] ?? config('app.name', 'Jepara Cargo Network'),
            'tagline' => $appSettings['app_tagline'] ?? 'Sistem Ekspedisi & Kargo Terpadu',
            'theme' => $appSettings['app_theme'] ?? '#8B5A2B',
            'contact' => $appSettings['app_contact'] ?? '',
            'description' => $appSettings['app_description'] ?? 'Platform Agregator Logistik & Ekspedisi Terintegrasi',
            'apk_url' => $appSettings['app_apk_url'] ?? '',
        ];
        $apkInfo = $this->getApkStatusInfo($appData['apk_url']);

        // 2. Ambil pengaturan khusus Ekspedisi (Tenant)
        $expedition = $user && $user->expedition_id ? Expedition::find($user->expedition_id) : null;
        $keys = ['company_name', 'company_contact', 'company_receipt_code', 'company_address', 'company_tagline', 'company_theme'];

        $settingsQuery = Setting::whereIn('key', $keys);
        if ($user && $user->expedition_id) {
            $settingsQuery->where('expedition_id', $user->expedition_id);
        } else {
            $settingsQuery->whereNull('expedition_id');
        }
        $settings = $settingsQuery->pluck('value', 'key')->toArray();

        $companyData = [
            'name' => $settings['company_name'] ?? ($expedition?->name ?? 'Jepara Cargo'),
            'contact' => $settings['company_contact'] ?? ($expedition?->phone ?? ''),
            'receipt_code' => $settings['company_receipt_code'] ?? ($expedition?->receipt_code ?? 'GFC'),
            'address' => $settings['company_address'] ?? ($expedition?->address ?? ''),
            'tagline' => $settings['company_tagline'] ?? ($expedition?->tagline ?? 'Sistem Operasional Terpadu'),
            'theme' => $settings['company_theme'] ?? ($expedition?->theme_color ?? '#8B5A2B'),
        ];

        $isSuperAdmin = $user && $user->expedition_id === null;

        $usersQuery = User::with(['warehouse', 'expedition']);
        if (! $isSuperAdmin && $user) {
            $usersQuery->where('expedition_id', $user->expedition_id);
        }
        $users = $usersQuery->latest()->get();

        $warehousesQuery = Warehouse::query();
        if (! $isSuperAdmin && $user) {
            $warehousesQuery->where('expedition_id', $user->expedition_id);
        }
        $warehouses = $warehousesQuery->get();
        $expeditions = Expedition::where('is_active', true)->get();

        // 3. Ambil konfigurasi GitHub Repository & Versi SHA
        $githubSettings = Setting::withoutGlobalScope('expedition')
            ->whereNull('expedition_id')
            ->whereIn('key', ['github_repo', 'github_branch', 'system_current_sha', 'github_token'])
            ->pluck('value', 'key')->toArray();

        $savedRepo = $githubSettings['github_repo'] ?? '';
        $configRepo = (string) config('services.github.repo', '');
        $detectedRepo = $isSuperAdmin ? app(UpdateService::class)->detectDefaultRepo() : null;

        $githubData = $isSuperAdmin ? [
            'repo' => $savedRepo ?: ($configRepo ?: ($detectedRepo ?? '')),
            'branch' => $githubSettings['github_branch'] ?? config('services.github.branch', 'main'),
            'current_sha' => $githubSettings['system_current_sha'] ?? null,
            'has_token' => ! empty($githubSettings['github_token']) || ! empty(config('services.github.token')),
            'is_saved' => ! empty($savedRepo),
            'detected_repo' => $detectedRepo,
        ] : null;

        // 4. Ambil konfigurasi Integrasi Real-time (Pusher / Reverb)
        $integrationKeys = [
            'broadcast_driver',
            'pusher_app_id', 'pusher_app_key', 'pusher_app_secret', 'pusher_app_cluster', 'pusher_scheme',
            'reverb_app_id', 'reverb_app_key', 'reverb_app_secret', 'reverb_host', 'reverb_port', 'reverb_scheme',
        ];
        $integrationSettings = Setting::withoutGlobalScope('expedition')
            ->whereNull('expedition_id')
            ->whereIn('key', $integrationKeys)
            ->pluck('value', 'key')->toArray();

        $integrationData = $isSuperAdmin ? [
            'driver' => $integrationSettings['broadcast_driver'] ?? env('BROADCAST_CONNECTION', 'pusher'),
            'pusher_app_id' => $integrationSettings['pusher_app_id'] ?? env('PUSHER_APP_ID', ''),
            'pusher_app_key' => $integrationSettings['pusher_app_key'] ?? env('PUSHER_APP_KEY', ''),
            'pusher_app_secret' => $integrationSettings['pusher_app_secret'] ?? env('PUSHER_APP_SECRET', ''),
            'pusher_app_cluster' => $integrationSettings['pusher_app_cluster'] ?? env('PUSHER_APP_CLUSTER', 'ap1'),
            'pusher_scheme' => $integrationSettings['pusher_scheme'] ?? env('PUSHER_SCHEME', 'https'),
            'reverb_app_id' => $integrationSettings['reverb_app_id'] ?? env('REVERB_APP_ID', ''),
            'reverb_app_key' => $integrationSettings['reverb_app_key'] ?? env('REVERB_APP_KEY', ''),
            'reverb_app_secret' => $integrationSettings['reverb_app_secret'] ?? env('REVERB_APP_SECRET', ''),
            'reverb_host' => $integrationSettings['reverb_host'] ?? env('REVERB_HOST', 'localhost'),
            'reverb_port' => $integrationSettings['reverb_port'] ?? env('REVERB_PORT', '8080'),
            'reverb_scheme' => $integrationSettings['reverb_scheme'] ?? env('REVERB_SCHEME', 'https'),
        ] : null;

        $aiData = null;
        $fcmData = null;
        if ($isSuperAdmin) {
            $aiConfig = app(AiRecipientParserService::class)->getConfig();
            $aiData = [
                'adapter' => $aiConfig['adapter'],
                'preset' => $aiConfig['preset'],
                'base_url' => $aiConfig['base_url'],
                'model' => $aiConfig['model'],
                'has_api_key' => $aiConfig['api_key'] !== '',
            ];

            $fcmConfig = app(FcmService::class)->getConfig();
            $fcmData = [
                'has_service_account' => $fcmConfig['has_service_account'],
                'service_account_email' => $fcmConfig['service_account_email'],
                'service_account_project_id' => $fcmConfig['service_account_project_id'],
                'project_id' => $fcmConfig['project_id'],
                'api_key' => $fcmConfig['api_key'],
                'auth_domain' => $fcmConfig['auth_domain'],
                'storage_bucket' => $fcmConfig['storage_bucket'],
                'messaging_sender_id' => $fcmConfig['messaging_sender_id'],
                'app_id' => $fcmConfig['app_id'],
                'vapid_key' => $fcmConfig['vapid_key'],
            ];
        }

        $backups = $isSuperAdmin ? app(BackupService::class)->getBackupsList() : [];

        return Inertia::render('Settings/Index', [
            'app' => $appData,
            'apkInfo' => $apkInfo,
            'company' => $companyData,
            'users' => $users,
            'expeditions' => $expeditions,
            'warehouses' => $warehouses,
            'currentExpedition' => $expedition,
            'github' => $githubData,
            'integration' => $integrationData,
            'ai' => $aiData,
            'fcm' => $fcmData,
            'backups' => $backups,
        ]);
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless(
            auth()->user() && auth()->user()->expedition_id === null,
            403,
            'Hanya Owner/Super Admin yang dapat mengubah informasi aplikasi.'
        );
    }

    /**
     * Ringkasan status file/link APK aktif untuk tampilan admin.
     *
     * @return array{has_uploaded_apk: bool, has_builtin_apk: bool, active_source: string, active_url: string, file_size_label: ?string, updated_at: ?string}
     */
    private function getApkStatusInfo(?string $customApkUrl = null): array
    {
        $disk = Storage::disk(Setting::UPLOADED_APK_DISK);
        $hasUploaded = $disk->exists(Setting::UPLOADED_APK_PATH);
        $builtinPath = public_path('downloads/jepara-cargo.apk');
        $hasBuiltin = file_exists($builtinPath);

        $activeSource = 'fallback';
        if (filled($customApkUrl)) {
            $activeSource = 'custom_url';
        } elseif ($hasUploaded) {
            $activeSource = 'uploaded_file';
        } elseif ($hasBuiltin) {
            $activeSource = 'builtin_file';
        }

        $sizeBytes = null;
        $updatedAt = null;
        if ($hasUploaded) {
            $sizeBytes = $disk->size(Setting::UPLOADED_APK_PATH);
            $updatedAt = Carbon::createFromTimestamp($disk->lastModified(Setting::UPLOADED_APK_PATH))
                ->timezone(config('app.timezone', 'Asia/Jakarta'))
                ->format('d M Y H:i');
        } elseif ($hasBuiltin) {
            $sizeBytes = filesize($builtinPath) ?: null;
            $mtime = filemtime($builtinPath);
            if ($mtime !== false) {
                $updatedAt = Carbon::createFromTimestamp($mtime)
                    ->timezone(config('app.timezone', 'Asia/Jakarta'))
                    ->format('d M Y H:i');
            }
        }

        $sizeLabel = null;
        if ($sizeBytes !== null) {
            $sizeLabel = $sizeBytes >= 1048576
                ? number_format($sizeBytes / 1048576, 2).' MB'
                : number_format($sizeBytes / 1024, 2).' KB';
        }

        return [
            'has_uploaded_apk' => $hasUploaded,
            'has_builtin_apk' => $hasBuiltin,
            'active_source' => $activeSource,
            'active_url' => filled($customApkUrl) ? $customApkUrl : route('download.apk'),
            'file_size_label' => $sizeLabel,
            'updated_at' => $updatedAt,
        ];
    }

    /**
     * Simpan pembaruan Data Aplikasi Utama (Platform Owner / Super Admin)
     */
    public function updateApp(Request $request)
    {
        $this->authorizeSuperAdmin();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'tagline' => 'nullable|string|max:255',
            'contact' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'theme' => 'required|string|regex:/^#[a-fA-F0-9]{6}$/',
            'apk_url' => [
                'nullable',
                'string',
                'max:2048',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $trimmed = trim((string) $value);
                    if ($trimmed === '') {
                        return;
                    }
                    $isRelative = str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//');
                    $isHttpUrl = filter_var($trimmed, FILTER_VALIDATE_URL) !== false
                        && in_array(strtolower((string) parse_url($trimmed, PHP_URL_SCHEME)), ['http', 'https'], true);

                    if (! $isRelative && ! $isHttpUrl) {
                        $fail('Link APK harus berupa URL valid (http/https) atau path lokal yang diawali "/".');
                    }
                },
            ],
        ]);

        $settingsToSave = [
            'app_name' => $validated['name'],
            'app_tagline' => $validated['tagline'] ?? '',
            'app_contact' => $validated['contact'] ?? '',
            'app_description' => $validated['description'] ?? '',
            'app_theme' => $validated['theme'],
            'app_apk_url' => isset($validated['apk_url']) ? trim($validated['apk_url']) : '',
        ];

        foreach ($settingsToSave as $key => $value) {
            Setting::withoutGlobalScope('expedition')->updateOrCreate(
                [
                    'key' => $key,
                    'expedition_id' => null,
                ],
                ['value' => $value]
            );
        }

        return redirect()->back()->with('success', 'Informasi Aplikasi (Platform Utama) berhasil diperbarui!');
    }

    /**
     * Unggah file APK Android langsung ke server agar terunduh di halaman yang sama.
     */
    public function uploadApk(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $request->validate([
            'apk_file' => [
                'required',
                'file',
                'max:204800', // Maksimal 200MB
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        $fail('Berkas APK tidak valid.');

                        return;
                    }

                    if (strtolower($value->getClientOriginalExtension()) !== 'apk') {
                        $fail('Format berkas harus berekstensi .apk.');

                        return;
                    }

                    $handle = @fopen($value->getRealPath(), 'rb');
                    $header = $handle ? fread($handle, 4) : '';
                    if ($handle) {
                        fclose($handle);
                    }

                    // Setiap berkas .apk Android yang valid diawali magic bytes arsip ZIP ("PK\x03\x04").
                    if ($header !== "PK\x03\x04") {
                        $fail('Isi berkas bukan paket APK Android yang valid.');
                    }
                },
            ],
        ], [
            'apk_file.required' => 'Pilih file .apk yang ingin diunggah.',
            'apk_file.max' => 'Ukuran file APK maksimal 200 MB.',
        ]);

        Storage::disk(Setting::UPLOADED_APK_DISK)->putFileAs(
            dirname(Setting::UPLOADED_APK_PATH),
            $request->file('apk_file'),
            basename(Setting::UPLOADED_APK_PATH)
        );

        // Kosongkan custom URL agar tombol Download APK langsung menyajikan file yang baru diunggah.
        Setting::withoutGlobalScope('expedition')->updateOrCreate(
            [
                'key' => 'app_apk_url',
                'expedition_id' => null,
            ],
            ['value' => '']
        );

        return response()->json([
            'status' => 'success',
            'message' => 'File APK berhasil diunggah dan langsung aktif untuk tombol Download APK!',
            'apk_info' => $this->getApkStatusInfo(''),
        ]);
    }

    /**
     * Hapus file APK yang diunggah admin dari server.
     */
    public function deleteApk(): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $disk = Storage::disk(Setting::UPLOADED_APK_DISK);
        if ($disk->exists(Setting::UPLOADED_APK_PATH)) {
            $disk->delete(Setting::UPLOADED_APK_PATH);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'File APK hasil unggahan telah dihapus dari server.',
            'apk_info' => $this->getApkStatusInfo(Setting::getPlatformValue('app_apk_url', '')),
        ]);
    }

    /**
     * Simpan pembaruan Data Perusahaan
     */
    public function updateCompany(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact' => 'required|string|max:255',
            'receipt_code' => 'required|string|max:10',
            'address' => 'required|string',
            'tagline' => 'nullable|string|max:255',
            'theme' => 'required|string|regex:/^#[a-fA-F0-9]{6}$/',
        ]);

        $user = auth()->user();
        $expeditionId = $user ? $user->expedition_id : null;

        $settingsToSave = [
            'company_name' => $validated['name'],
            'company_contact' => $validated['contact'],
            'company_receipt_code' => strtoupper($validated['receipt_code']),
            'company_address' => $validated['address'],
            'company_tagline' => $validated['tagline'] ?? '',
            'company_theme' => $validated['theme'],
        ];

        foreach ($settingsToSave as $key => $value) {
            Setting::updateOrCreate(
                [
                    'key' => $key,
                    'expedition_id' => $expeditionId,
                ],
                ['value' => $value]
            );
        }

        // Jika user adalah admin ekspedisi, update juga data master tabel expeditions
        if ($expeditionId) {
            Expedition::where('id', $expeditionId)->update([
                'name' => $validated['name'],
                'phone' => $validated['contact'],
                'receipt_code' => strtoupper($validated['receipt_code']),
                'address' => $validated['address'],
                'tagline' => $validated['tagline'] ?? '',
                'theme_color' => $validated['theme'],
            ]);
        }

        return redirect()->back()->with('success', 'Data Perusahaan berhasil diperbarui!');
    }

    /**
     * Simpan pembaruan Konfigurasi Integrasi Real-time (Pusher / Reverb)
     */
    public function updateIntegration(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->expedition_id === null, 403, 'Hanya Owner/Super Admin yang dapat mengubah konfigurasi integrasi.');

        $validated = $request->validate([
            'driver' => 'required|in:pusher,reverb,log',
            'pusher_app_id' => 'nullable|string',
            'pusher_app_key' => 'nullable|string',
            'pusher_app_secret' => 'nullable|string',
            'pusher_app_cluster' => 'nullable|string',
            'pusher_scheme' => 'nullable|in:https,http',
            'reverb_app_id' => 'nullable|string',
            'reverb_app_key' => 'nullable|string',
            'reverb_app_secret' => 'nullable|string',
            'reverb_host' => 'nullable|string',
            'reverb_port' => 'nullable|string',
            'reverb_scheme' => 'nullable|in:https,http',
        ]);

        $settingsToSave = [
            'broadcast_driver' => $validated['driver'],
            'pusher_app_id' => $validated['pusher_app_id'] ?? '',
            'pusher_app_key' => $validated['pusher_app_key'] ?? '',
            'pusher_app_secret' => $validated['pusher_app_secret'] ?? '',
            'pusher_app_cluster' => $validated['pusher_app_cluster'] ?? 'ap1',
            'pusher_scheme' => $validated['pusher_scheme'] ?? 'https',
            'reverb_app_id' => $validated['reverb_app_id'] ?? '',
            'reverb_app_key' => $validated['reverb_app_key'] ?? '',
            'reverb_app_secret' => $validated['reverb_app_secret'] ?? '',
            'reverb_host' => $validated['reverb_host'] ?? 'localhost',
            'reverb_port' => $validated['reverb_port'] ?? '8080',
            'reverb_scheme' => $validated['reverb_scheme'] ?? 'https',
        ];

        foreach ($settingsToSave as $key => $value) {
            Setting::withoutGlobalScope('expedition')->updateOrCreate(
                [
                    'key' => $key,
                    'expedition_id' => null,
                ],
                ['value' => $value]
            );
        }

        // Sinkronkan juga ke file .env
        $this->updateEnvFile([
            'BROADCAST_CONNECTION' => $validated['driver'],
            'PUSHER_APP_ID' => $validated['pusher_app_id'] ?? '',
            'PUSHER_APP_KEY' => $validated['pusher_app_key'] ?? '',
            'PUSHER_APP_SECRET' => $validated['pusher_app_secret'] ?? '',
            'PUSHER_APP_CLUSTER' => $validated['pusher_app_cluster'] ?? 'ap1',
            'PUSHER_SCHEME' => $validated['pusher_scheme'] ?? 'https',
            'REVERB_APP_ID' => $validated['reverb_app_id'] ?? '',
            'REVERB_APP_KEY' => $validated['reverb_app_key'] ?? '',
            'REVERB_APP_SECRET' => $validated['reverb_app_secret'] ?? '',
            'REVERB_HOST' => $validated['reverb_host'] ?? 'localhost',
            'REVERB_PORT' => $validated['reverb_port'] ?? '8080',
            'REVERB_SCHEME' => $validated['reverb_scheme'] ?? 'https',
        ]);

        return redirect()->back()->with('success', 'Konfigurasi Integrasi Real-time berhasil diperbarui!');
    }

    /**
     * Kirim broadcast uji coba untuk mengetes koneksi WebSocket
     */
    public function testBroadcast(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->expedition_id === null, 403, 'Akses ditolak.');

        try {
            $settings = Setting::withoutGlobalScope('expedition')
                ->whereNull('expedition_id')
                ->whereIn('key', [
                    'broadcast_driver',
                    'pusher_app_id', 'pusher_app_key', 'pusher_app_secret', 'pusher_app_cluster', 'pusher_scheme',
                    'reverb_app_id', 'reverb_app_key', 'reverb_app_secret', 'reverb_host', 'reverb_port', 'reverb_scheme',
                ])
                ->pluck('value', 'key')->toArray();

            $driver = $request->input('driver') ?: ($settings['broadcast_driver'] ?? 'pusher');

            if ($driver === 'pusher') {
                $appId = $request->input('pusher_app_id') ?: ($settings['pusher_app_id'] ?? env('PUSHER_APP_ID', ''));
                $key = $request->input('pusher_app_key') ?: ($settings['pusher_app_key'] ?? env('PUSHER_APP_KEY', ''));
                $secret = $request->input('pusher_app_secret') ?: ($settings['pusher_app_secret'] ?? env('PUSHER_APP_SECRET', ''));
                $cluster = $request->input('pusher_app_cluster') ?: ($settings['pusher_app_cluster'] ?? env('PUSHER_APP_CLUSTER', 'ap1'));
                $scheme = $request->input('pusher_scheme') ?: ($settings['pusher_scheme'] ?? env('PUSHER_SCHEME', 'https'));

                if (empty($appId) || empty($key) || empty($secret)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'App ID, App Key, dan App Secret Pusher wajib diisi sebelum melakukan tes.',
                    ], 422);
                }

                config([
                    'broadcasting.default' => 'pusher',
                    'broadcasting.connections.pusher.driver' => 'pusher',
                    'broadcasting.connections.pusher.key' => $key,
                    'broadcasting.connections.pusher.secret' => $secret,
                    'broadcasting.connections.pusher.app_id' => $appId,
                    'broadcasting.connections.pusher.options.cluster' => $cluster,
                    'broadcasting.connections.pusher.options.host' => 'api-'.($cluster ?: 'ap1').'.pusher.com',
                    'broadcasting.connections.pusher.options.scheme' => $scheme,
                    'broadcasting.connections.pusher.options.useTLS' => ($scheme === 'https'),
                ]);
            } elseif ($driver === 'reverb') {
                $appId = $request->input('reverb_app_id') ?: ($settings['reverb_app_id'] ?? env('REVERB_APP_ID', ''));
                $key = $request->input('reverb_app_key') ?: ($settings['reverb_app_key'] ?? env('REVERB_APP_KEY', ''));
                $secret = $request->input('reverb_app_secret') ?: ($settings['reverb_app_secret'] ?? env('REVERB_APP_SECRET', ''));
                $host = $request->input('reverb_host') ?: ($settings['reverb_host'] ?? env('REVERB_HOST', 'localhost'));
                $port = $request->input('reverb_port') ?: ($settings['reverb_port'] ?? env('REVERB_PORT', 8080));
                $scheme = $request->input('reverb_scheme') ?: ($settings['reverb_scheme'] ?? env('REVERB_SCHEME', 'https'));

                config([
                    'broadcasting.default' => 'reverb',
                    'broadcasting.connections.reverb.driver' => 'reverb',
                    'broadcasting.connections.reverb.key' => $key,
                    'broadcasting.connections.reverb.secret' => $secret,
                    'broadcasting.connections.reverb.app_id' => $appId,
                    'broadcasting.connections.reverb.options.host' => $host,
                    'broadcasting.connections.reverb.options.port' => (int) $port,
                    'broadcasting.connections.reverb.options.scheme' => $scheme,
                    'broadcasting.connections.reverb.options.useTLS' => ($scheme === 'https'),
                ]);
            } else {
                return response()->json([
                    'status' => 'warning',
                    'message' => 'Driver saat ini adalah "log". Untuk menguji WebSocket real-time, pilih Pusher atau Reverb.',
                ]);
            }

            // Reset driver cache agar instance baru dibuat dengan kredensial yang baru
            app('Illuminate\Broadcasting\BroadcastManager')->forgetDrivers();

            broadcast(new TestBroadcastEvent("Koneksi {$driver} Berhasil! Waktu: ".now()->format('H:i:s').' WIB'));

            return response()->json([
                'status' => 'success',
                'message' => 'Event tes berhasil dikirim ke Pusher (Cluster: '.($cluster ?? '-').')! Memeriksa respon balik di browser...',
                'driver' => $driver,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengirim event broadcast ke Pusher: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper untuk memperbarui nilai di file .env
     */
    protected function updateEnvFile(array $data)
    {
        if (app()->environment('testing')) {
            return;
        }

        $envPath = base_path('.env');
        if (! file_exists($envPath)) {
            return;
        }

        $envContent = file_get_contents($envPath);

        foreach ($data as $key => $value) {
            $value = trim($value ?? '');
            if (preg_match('/\s/', $value)) {
                $formattedValue = '"'.addcslashes($value, '"').'"';
            } else {
                $formattedValue = $value;
            }

            if (preg_match("/^{$key}=.*/m", $envContent)) {
                $envContent = preg_replace("/^{$key}=.*/m", "{$key}={$formattedValue}", $envContent);
            } else {
                $envContent .= "\n{$key}={$formattedValue}";
            }
        }

        @file_put_contents($envPath, $envContent);
    }

    /**
     * Simpan pengaturan Integrasi AI Global (Owner / Super Admin).
     */
    public function updateAiIntegration(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin();

        $validated = $request->validate([
            'ai_adapter' => 'required|in:openai_compatible,gemini,anthropic',
            'ai_preset' => 'required|string|max:50',
            'ai_base_url' => 'nullable|string|max:500',
            'ai_api_key' => 'nullable|string|max:500',
            'ai_model' => 'required|string|max:150',
        ]);

        $existingKey = (string) (Setting::withoutGlobalScope('expedition')
            ->whereNull('expedition_id')
            ->where('key', 'ai_api_key')
            ->value('value') ?? '');

        $apiKeyToSave = trim((string) ($validated['ai_api_key'] ?? '')) !== ''
            ? trim((string) $validated['ai_api_key'])
            : $existingKey;

        $settingsToSave = [
            'ai_adapter' => $validated['ai_adapter'],
            'ai_preset' => $validated['ai_preset'],
            'ai_base_url' => trim((string) ($validated['ai_base_url'] ?? '')),
            'ai_api_key' => $apiKeyToSave,
            'ai_model' => trim($validated['ai_model']),
        ];

        foreach ($settingsToSave as $key => $value) {
            Setting::withoutGlobalScope('expedition')->updateOrCreate(
                [
                    'key' => $key,
                    'expedition_id' => null,
                ],
                ['value' => $value]
            );
        }

        $this->updateEnvFile([
            'AI_ADAPTER' => $settingsToSave['ai_adapter'],
            'AI_PRESET' => $settingsToSave['ai_preset'],
            'AI_BASE_URL' => $settingsToSave['ai_base_url'],
            'AI_API_KEY' => $settingsToSave['ai_api_key'],
            'AI_MODEL' => $settingsToSave['ai_model'],
        ]);

        return redirect()->back()->with('success', 'Konfigurasi AI Autofill berhasil disimpan!');
    }

    /**
     * Uji coba koneksi ke provider AI yang dipilih.
     */
    public function testAiIntegration(Request $request, AiRecipientParserService $aiParser): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $validated = $request->validate([
            'ai_adapter' => 'required|in:openai_compatible,gemini,anthropic',
            'ai_preset' => 'required|string|max:50',
            'ai_base_url' => 'nullable|string|max:500',
            'ai_api_key' => 'nullable|string|max:500',
            'ai_model' => 'required|string|max:150',
        ]);

        try {
            $res = $aiParser->testConnection($validated);

            return response()->json([
                'status' => 'success',
                'message' => "Koneksi AI ({$res['provider']} · {$res['model']}) berhasil!",
                'reply' => $res['reply'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Simpan konfigurasi Firebase Cloud Messaging (FCM) Global.
     */
    public function updateFcmIntegration(Request $request, FcmService $fcmService): RedirectResponse
    {
        $this->authorizeSuperAdmin();

        $validated = $request->validate([
            'fcm_service_account_file' => 'nullable|file|max:2048',
            'fcm_service_account_json' => 'nullable|string',
            'fcm_project_id' => 'nullable|string|max:150',
            'fcm_api_key' => 'nullable|string|max:255',
            'fcm_auth_domain' => 'nullable|string|max:255',
            'fcm_storage_bucket' => 'nullable|string|max:255',
            'fcm_messaging_sender_id' => 'nullable|string|max:100',
            'fcm_app_id' => 'nullable|string|max:255',
            'fcm_vapid_key' => 'nullable|string|max:255',
        ]);

        $serviceAccountJson = '';
        if ($request->hasFile('fcm_service_account_file')) {
            $serviceAccountJson = trim((string) file_get_contents($request->file('fcm_service_account_file')->getRealPath()));
        } elseif (trim((string) ($validated['fcm_service_account_json'] ?? '')) !== '') {
            $serviceAccountJson = trim((string) $validated['fcm_service_account_json']);
        } else {
            $serviceAccountJson = $fcmService->getConfig()['service_account_json'];
        }

        $decodedSa = $serviceAccountJson !== '' ? json_decode($serviceAccountJson, true) : null;
        if ($serviceAccountJson !== '' && (! is_array($decodedSa) || empty($decodedSa['client_email']) || empty($decodedSa['private_key']))) {
            return redirect()->back()->withErrors([
                'fcm_service_account_json' => 'File atau JSON Service Account Firebase tidak valid.',
            ]);
        }

        if ($serviceAccountJson !== '' && ! app()->environment('testing')) {
            @file_put_contents(storage_path('app/firebase-service-account.json'), $serviceAccountJson);
        }

        $projectId = trim((string) ($validated['fcm_project_id'] ?? ''));
        if ($projectId === '' && is_array($decodedSa) && ! empty($decodedSa['project_id'])) {
            $projectId = trim((string) $decodedSa['project_id']);
        }

        $settingsToSave = [
            'fcm_service_account_json' => $serviceAccountJson,
            'fcm_project_id' => $projectId,
            'fcm_api_key' => trim((string) ($validated['fcm_api_key'] ?? '')),
            'fcm_auth_domain' => trim((string) ($validated['fcm_auth_domain'] ?? '')),
            'fcm_storage_bucket' => trim((string) ($validated['fcm_storage_bucket'] ?? '')),
            'fcm_messaging_sender_id' => trim((string) ($validated['fcm_messaging_sender_id'] ?? '')),
            'fcm_app_id' => trim((string) ($validated['fcm_app_id'] ?? '')),
            'fcm_vapid_key' => trim((string) ($validated['fcm_vapid_key'] ?? '')),
        ];

        foreach ($settingsToSave as $key => $value) {
            Setting::withoutGlobalScope('expedition')->updateOrCreate(
                [
                    'key' => $key,
                    'expedition_id' => null,
                ],
                ['value' => $value]
            );
        }

        $this->updateEnvFile([
            'FCM_PROJECT_ID' => $settingsToSave['fcm_project_id'],
            'FCM_API_KEY' => $settingsToSave['fcm_api_key'],
            'FCM_AUTH_DOMAIN' => $settingsToSave['fcm_auth_domain'],
            'FCM_STORAGE_BUCKET' => $settingsToSave['fcm_storage_bucket'],
            'FCM_MESSAGING_SENDER_ID' => $settingsToSave['fcm_messaging_sender_id'],
            'FCM_APP_ID' => $settingsToSave['fcm_app_id'],
            'FCM_VAPID_KEY' => $settingsToSave['fcm_vapid_key'],
        ]);

        return redirect()->back()->with('success', 'Konfigurasi Firebase Cloud Messaging (FCM) berhasil disimpan!');
    }

    /**
     * Menguji kredensial FCM Service Account dan mengirim push tes ke perangkat user aktif (jika terdaftar).
     */
    public function testFcmIntegration(Request $request, FcmService $fcmService): JsonResponse
    {
        $this->authorizeSuperAdmin();

        try {
            $overrideJson = trim((string) $request->input('fcm_service_account_json', ''));
            $verified = $fcmService->verifyCredentials($overrideJson !== '' ? $overrideJson : null);

            $pushResult = $fcmService->sendToUsers(
                [$request->user()->id],
                'Tes Push Notification FCM',
                'Koneksi Firebase Cloud Messaging berhasil aktif pada '.now()->format('H:i:s').' WIB.',
                ['url' => '/settings', 'type' => 'fcm_test']
            );

            $detail = $pushResult['total'] > 0
                ? " Notifikasi tes terkirim ke {$pushResult['sent']}/{$pushResult['total']} perangkat Anda."
                : ' Belum ada perangkat Anda yang mengaktifkan izin notifikasi — aktifkan izin notifikasi di browser/HP lalu coba lagi.';

            return response()->json([
                'status' => 'success',
                'message' => "Kredensial FCM Project ({$verified['project_id']}) valid!{$detail}",
                'push_result' => $pushResult,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
