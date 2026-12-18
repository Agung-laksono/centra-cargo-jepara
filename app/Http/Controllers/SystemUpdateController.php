<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\BackupService;
use App\Services\UpdateService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemUpdateController extends Controller
{
    /**
     * Pastikan pengguna adalah Super Admin Platform Pusat (Owner)
     */
    private function authorizeAdmin(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->expedition_id === null && in_array($user->role, ['ADMIN', 'SUPER_ADMIN', 'OWNER'], true),
            403,
            'Akses ditolak. Fitur pembaruan sistem hanya dapat diakses oleh Super Admin / Pemilik Platform.'
        );
    }

    /**
     * Cek status pembaruan & daftar 5 commit terakhir ke GitHub
     */
    public function check(Request $request, UpdateService $updateService): JsonResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'repo' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:100',
            'token' => 'nullable|string|max:255',
        ]);

        $repo = $validated['repo']
            ?? Setting::getPlatformValue('github_repo')
            ?? config('services.github.repo', '');

        $branch = $validated['branch']
            ?? Setting::getPlatformValue('github_branch')
            ?? config('services.github.branch', 'main');

        if (empty(trim((string) $repo))) {
            return response()->json([
                'status' => 'error',
                'message' => 'Nama Repository GitHub belum diatur. Masukkan format Username/NamaRepo.',
            ], 422);
        }

        $result = $updateService->checkLatestUpdate(
            (string) $repo,
            (string) $branch,
            $validated['token'] ?? null
        );

        if (($result['status'] ?? 'error') !== 'success') {
            return response()->json($result, 422);
        }

        // Simpan otomatis konfigurasi repo/branch (dan token baru bila diisi) ketika koneksi GitHub valid
        Setting::setPlatformValue('github_repo', (string) ($result['repo'] ?? $updateService->normalizeRepo((string) $repo)));
        Setting::setPlatformValue('github_branch', (string) ($result['branch'] ?? trim((string) $branch)));
        if (! empty($validated['token'])) {
            Setting::setPlatformValue('github_token', $updateService->encryptToken($validated['token']));
        }

        $result['is_saved'] = true;
        $result['has_token'] = ! empty(Setting::getPlatformValue('github_token')) || ! empty(config('services.github.token'));

        return response()->json($result);
    }

    /**
     * Simpan Konfigurasi Repository GitHub ke Database
     */
    public function saveConfig(Request $request, UpdateService $updateService): JsonResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'repo' => 'required|string|max:255',
            'branch' => 'required|string|max:100',
            'token' => 'nullable|string|max:255',
        ]);

        $normalizedRepo = $updateService->normalizeRepo($validated['repo']);
        if (! $updateService->isValidRepoFormat($normalizedRepo)) {
            return response()->json([
                'status' => 'error',
                'message' => "Format Repository GitHub tidak valid ('{$normalizedRepo}'). Gunakan format Username/NamaRepo atau URL GitHub yang valid.",
            ], 422);
        }

        $branch = trim($validated['branch']) ?: 'main';

        Setting::setPlatformValue('github_repo', $normalizedRepo);
        Setting::setPlatformValue('github_branch', $branch);

        if (! empty($validated['token'])) {
            Setting::setPlatformValue('github_token', $updateService->encryptToken($validated['token']));
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Pengaturan GitHub Repository berhasil disimpan.',
            'repo' => $normalizedRepo,
            'branch' => $branch,
            'has_token' => ! empty(Setting::getPlatformValue('github_token')) || ! empty(config('services.github.token')),
        ]);
    }

    /**
     * Jalankan Pembaruan Sistem / Rollback secara Bertahap (Step 1-4)
     */
    public function executeStep(Request $request, UpdateService $updateService): JsonResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'step' => 'required|integer|in:1,2,3,4',
            'repo' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:100',
            'token' => 'nullable|string|max:255',
            'commit_sha' => 'nullable|string|max:64',
        ]);

        $step = (int) $validated['step'];
        $repo = $validated['repo']
            ?? Setting::getPlatformValue('github_repo')
            ?? config('services.github.repo', '');

        $branch = $validated['branch']
            ?? Setting::getPlatformValue('github_branch')
            ?? config('services.github.branch', 'main');

        $token = $validated['token'] ?? null;
        $commitSha = ! empty($validated['commit_sha']) ? trim($validated['commit_sha']) : null;

        try {
            switch ($step) {
                case 1:
                    // Fase 1: Backup Database & Media
                    $backupResult = $updateService->createBackup();

                    return response()->json([
                        'status' => 'success',
                        'step' => 1,
                        'message' => 'Fase 1/4 Selesai: ' . ($backupResult['message'] ?? 'Database & berkas penting berhasil diamankan.'),
                        'data' => $backupResult,
                    ]);

                case 2:
                    // Fase 2: Unduh File ZIP dari GitHub (target commit SHA tertentu atau branch)
                    if (empty(trim((string) $repo))) {
                        throw new Exception('Repository GitHub belum diatur.');
                    }
                    $updateService->downloadUpdate((string) $repo, (string) $branch, $token, $commitSha);
                    $targetLabel = $commitSha
                        ? 'commit ' . substr($commitSha, 0, 7)
                        : "branch '{$branch}'";

                    return response()->json([
                        'status' => 'success',
                        'step' => 2,
                        'message' => "Fase 2/4 Selesai: Paket kode untuk {$targetLabel} berhasil diunduh.",
                    ]);

                case 3:
                    // Fase 3: Aktifkan Maintenance Mode, Ekstrak dan Timpa File Aplikasi
                    app(BackupService::class)->enableMaintenanceMode();
                    $applyResult = $updateService->extractAndApplyUpdate();
                    $composerNote = ! empty($applyResult['composer_changed'])
                        ? ' (Catatan: composer.lock berubah, pastikan dependensi vendor diperbarui bila ada package baru).'
                        : '';

                    return response()->json([
                        'status' => 'success',
                        'step' => 3,
                        'message' => 'Fase 3/4 Selesai: Berkas sistem berhasil diperbarui dan ditimpa secara aman (Mode Pemeliharaan Aktif).' . $composerNote,
                        'data' => $applyResult,
                    ]);

                case 4:
                    // Fase 4: Migrasi & Reset Cache, lalu Buka kembali Maintenance Mode
                    try {
                        $updateService->finalizeUpdate($commitSha);
                    } finally {
                        app(BackupService::class)->disableMaintenanceMode();
                    }

                    return response()->json([
                        'status' => 'success',
                        'step' => 4,
                        'message' => 'Pembaruan Selesai 100%! Sistem berhasil diperbarui dan dibuka kembali secara normal.',
                        'current_sha' => $commitSha,
                    ]);
            }
        } catch (Exception $e) {
            // Pastikan maintenance mode selalu dinonaktifkan jika terjadi error agar sistem tidak terkunci
            app(BackupService::class)->disableMaintenanceMode();

            return response()->json([
                'status' => 'error',
                'step' => $step,
                'message' => 'Gagal pada Fase ' . $step . ': ' . $e->getMessage(),
            ], 500);
        }

        return response()->json(['status' => 'error', 'message' => 'Tahap tidak valid.'], 400);
    }

    /**
     * Nonaktifkan Maintenance Mode darurat (bila ada error tak terduga)
     */
    public function emergencyUp(): JsonResponse
    {
        $this->authorizeAdmin();
        app(BackupService::class)->disableMaintenanceMode();

        return response()->json([
            'status' => 'success',
            'message' => 'Mode pemeliharaan sistem berhasil dinonaktifkan.',
        ]);
    }
}
