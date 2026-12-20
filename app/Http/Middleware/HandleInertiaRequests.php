<?php

namespace App\Http\Middleware;

use App\Http\Controllers\DriverOnboardingController;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\ManifestReassignRequest;
use App\Models\Setting;
use App\Services\FcmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // 1. Pengaturan Utama Platform / Aplikasi (Global / Owner)
        $appName = config('app.name', 'Jepara Cargo Network');
        $appTagline = 'Sistem Ekspedisi & Kargo Terpadu';
        $appTheme = '#8B5A2B';
        $appContact = '';

        try {
            if (Schema::hasTable('settings')) {
                $appSettings = Setting::withoutGlobalScope('expedition')
                    ->whereNull('expedition_id')
                    ->whereIn('key', ['app_name', 'app_tagline', 'app_theme', 'app_contact', 'company_name', 'company_tagline', 'company_theme', 'company_contact'])
                    ->pluck('value', 'key')->toArray();

                $appName = $appSettings['app_name'] ?? ($appSettings['company_name'] ?? $appName);
                $appTagline = $appSettings['app_tagline'] ?? ($appSettings['company_tagline'] ?? $appTagline);
                $appTheme = $appSettings['app_theme'] ?? ($appSettings['company_theme'] ?? $appTheme);
                $appContact = $appSettings['app_contact'] ?? ($appSettings['company_contact'] ?? '');
            }
        } catch (\Exception $e) {
        }

        // 2. Pengaturan Ekspedisi / Perusahaan (Tenant)
        $companyName = $appName;
        $companyContact = $appContact;
        $companyTagline = $appTagline;
        $companyTheme = $appTheme;

        try {
            $user = $request->user();
            if ($user && $user->expedition_id) {
                $expedition = Expedition::find($user->expedition_id);
                if ($expedition) {
                    $companyName = $expedition->name;
                    $companyContact = $expedition->phone ?? '';
                    $companyTagline = $expedition->tagline ?? 'Sistem Operasional Terpadu';
                    $companyTheme = $expedition->theme_color ?? '#8B5A2B';
                }
            } elseif ($request->filled('token') && ($request->is('supir*') || $request->is('tracking*'))) {
                $manifest = Manifest::with('expedition')->where('magic_link_token', $request->token)->first();
                if ($manifest && $manifest->expedition) {
                    $companyName = $manifest->expedition->name;
                    $companyContact = $manifest->expedition->phone ?? '';
                    $companyTagline = $manifest->expedition->tagline ?? 'Sistem Operasional Terpadu';
                    $companyTheme = $manifest->expedition->theme_color ?? '#8B5A2B';
                }
            }
        } catch (\Exception $e) {
        }

        $pendingDriverVerificationsCount = 0;
        $pendingManifestReassignCount = 0;
        try {
            $authUser = $request->user();
            if ($authUser && ! in_array($authUser->role, ['DRIVER_PICKUP', 'DRIVER_LINTAS', 'GUDANG', 'KEUANGAN'], true)) {
                if ($authUser->expedition_id === null && in_array($authUser->role, ['ADMIN', 'SUPER_ADMIN', 'OWNER'], true)) {
                    $pendingDriverVerificationsCount = Driver::withoutGlobalScope('expedition')
                        ->whereNull('expedition_id')
                        ->whereDoesntHave('partnerships')
                        ->where('kyc_status', 'PENDING')
                        ->count();
                } elseif ($authUser->expedition_id !== null) {
                    $pendingDriverVerificationsCount = DriverExpedition::where('expedition_id', $authUser->expedition_id)
                        ->where('status', 'PENDING')
                        ->count();
                }
            }
            if ($authUser && ! in_array($authUser->role, ['DRIVER_PICKUP', 'DRIVER_LINTAS'], true)) {
                $reassignQuery = ManifestReassignRequest::where('status', 'PENDING');
                if ($authUser->expedition_id !== null) {
                    $reassignQuery->where('expedition_id', $authUser->expedition_id);
                }
                $pendingManifestReassignCount = $reassignQuery->count();
            }
        } catch (\Throwable) {
        }

        $driverPhotoUrl = null;
        $driverBlock = [
            'is_blocked' => false,
            'reason' => null,
            'blocked_at' => null,
        ];
        try {
            $authUser = $request->user();
            if ($authUser && in_array($authUser->role, ['DRIVER_PICKUP', 'DRIVER_LINTAS'], true)) {
                $driverRecord = DriverOnboardingController::findDriverForUser($authUser);
                if ($driverRecord) {
                    $driverPhotoUrl = DriverOnboardingController::resolvePublicPhotoUrl(
                        $driverRecord->avatar_path ?: $driverRecord->selfie_photo_path
                    );
                    $driverBlock = [
                        'is_blocked' => (bool) $driverRecord->is_blocked,
                        'reason' => $driverRecord->blocked_reason,
                        'blocked_at' => $driverRecord->blocked_at ? $driverRecord->blocked_at->format('d/m/Y H:i') : null,
                    ];
                }
            }
        } catch (\Throwable) {
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? $request->user()->load('expedition') : null,
                'driver_photo_url' => $driverPhotoUrl,
                'driver_block' => $driverBlock,
                'is_super_admin' => $request->user() ? ($request->user()->expedition_id === null) : false,
                'pending_driver_verifications_count' => $pendingDriverVerificationsCount,
                'pending_manifest_reassign_count' => $pendingManifestReassignCount,
            ],
            'app' => [
                'name' => $appName,
                'tagline' => $appTagline,
                'theme' => $appTheme,
                'contact' => $appContact,
            ],
            'company' => [
                'name' => $companyName,
                'contact' => $companyContact,
                'tagline' => $companyTagline,
                'theme' => $companyTheme,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'print_url' => fn () => $request->session()->get('print_url'),
                'tracking_number' => fn () => $request->session()->get('tracking_number'),
                'created_sender' => fn () => $request->session()->get('created_sender'),
                'wa_link' => fn () => $request->session()->get('wa_link'),
                'magic_url' => fn () => $request->session()->get('magic_url'),
            ],
            'broadcasting' => [
                'driver' => config('broadcasting.default', 'log'),
                'key' => config('broadcasting.default') === 'reverb'
                    ? config('broadcasting.connections.reverb.key')
                    : config('broadcasting.connections.pusher.key'),
                'cluster' => config('broadcasting.connections.pusher.options.cluster', 'ap1'),
                'host' => config('broadcasting.connections.reverb.options.host', 'localhost'),
                'port' => config('broadcasting.connections.reverb.options.port', 8080),
                'scheme' => config('broadcasting.connections.reverb.options.scheme', 'https'),
            ],
            'fcm_web' => fn () => $request->user()
                ? app(FcmService::class)->getWebConfig()
                : ['enabled' => false],
        ];
    }
}
