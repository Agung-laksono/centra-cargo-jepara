<?php

namespace App\Services;

use App\Models\Setting;
use Exception;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ZipArchive;

class UpdateService
{
    private string $tempZipPath;

    private string $extractPath;

    public function __construct()
    {
        $this->tempZipPath = storage_path('app/temp_update.zip');
        $this->extractPath = storage_path('app/temp_update_extracted');
    }

    /**
     * Normalisasi input repository GitHub menjadi format owner/repo.
     */
    public function normalizeRepo(string $repo): string
    {
        $normalized = trim($repo);
        $normalized = preg_replace('#^https?://(www\.)?github\.com/#i', '', $normalized);
        $normalized = preg_replace('#\.git$#i', '', $normalized);
        $normalized = trim($normalized, "/ \t\n\r\0\x0B");

        // Jika user menyertakan /tree/... atau /commits/... dari URL browser GitHub, ambil owner/repo saja
        $segments = array_values(array_filter(explode('/', $normalized), fn ($s) => $s !== ''));
        if (count($segments) >= 2) {
            return $segments[0] . '/' . $segments[1];
        }

        return $normalized;
    }

    /**
     * Validasi format owner/repo.
     */
    public function isValidRepoFormat(string $repo): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo);
    }

    /**
     * Deteksi repository GitHub bawaan dari git remote origin lokal (jika tersedia).
     */
    public function detectDefaultRepo(): ?string
    {
        if (! File::exists(base_path('.git'))) {
            return null;
        }

        $gitOutput = [];
        $exitCode = 1;
        @exec('git config --get remote.origin.url 2>/dev/null', $gitOutput, $exitCode);

        if ($exitCode !== 0 || empty($gitOutput[0])) {
            return null;
        }

        $rawUrl = trim($gitOutput[0]);
        $rawUrl = (string) preg_replace('#^git@github\.com:#i', 'https://github.com/', $rawUrl);
        $normalized = $this->normalizeRepo($rawUrl);

        return $this->isValidRepoFormat($normalized) ? $normalized : null;
    }

    /**
     * Enkripsi token GitHub sebelum disimpan ke database.
     */
    public function encryptToken(string $token): string
    {
        return Crypt::encryptString(trim($token));
    }

    /**
     * Dapatkan token GitHub dari override UI, database Setting, atau config/services.php.
     */
    private function getGitHubToken(?string $overrideToken = null): ?string
    {
        if (! empty($overrideToken)) {
            return trim($overrideToken);
        }

        $stored = Setting::getPlatformValue('github_token');
        if (! empty($stored)) {
            try {
                return Crypt::decryptString($stored);
            } catch (DecryptException) {
                // Kompatibilitas mundur jika token lama masih tersimpan plaintext
                return $stored;
            }
        }

        $configToken = config('services.github.token');

        return ! empty($configToken) ? trim((string) $configToken) : null;
    }

    /**
     * Header HTTP untuk request ke GitHub.
     */
    private function getHeaders(?string $overrideToken = null): array
    {
        $headers = [
            'User-Agent' => 'JeparaCargo-Update-System',
            'Cache-Control' => 'no-cache',
            'Accept' => 'application/vnd.github+json',
        ];

        $token = $this->getGitHubToken($overrideToken);
        if (! empty($token)) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * Buat HTTP client GitHub dengan opsi verifikasi SSL dari konfigurasi.
     */
    private function httpClient(): PendingRequest
    {
        $verifySsl = filter_var(config('services.github.verify_ssl', true), FILTER_VALIDATE_BOOLEAN);

        return Http::withOptions(['verify' => $verifySsl]);
    }

    /**
     * Ambil SHA commit lokal yang sedang terpasang.
     */
    public function getLocalSha(): ?string
    {
        $localSha = Setting::getPlatformValue('system_current_sha');

        if (! $localSha && file_exists(base_path('.git'))) {
            @exec('git rev-parse HEAD', $gitOutput);
            $localSha = $gitOutput[0] ?? null;
        }

        return $localSha ?: null;
    }

    /**
     * Cek versi terbaru & daftar 5 commit terakhir dari GitHub API.
     */
    public function checkLatestUpdate(string $repo, string $branch = 'main', ?string $token = null): array
    {
        $repo = $this->normalizeRepo($repo);
        $branch = trim($branch) ?: 'main';

        if (! $this->isValidRepoFormat($repo)) {
            return [
                'status' => 'error',
                'message' => "Format Repository GitHub tidak valid ('{$repo}'). Gunakan format Username/NamaRepo atau URL GitHub yang valid.",
            ];
        }

        $timestamp = now()->timestamp;

        try {
            $response = $this->httpClient()
                ->withHeaders($this->getHeaders($token))
                ->timeout(15)
                ->get("https://api.github.com/repos/{$repo}/commits", [
                    'sha' => $branch,
                    'per_page' => 5,
                    't' => $timestamp,
                ]);

            if ($response->successful()) {
                $items = $response->json();

                if (! is_array($items) || count($items) === 0 || ! isset($items[0]['sha'])) {
                    return [
                        'status' => 'error',
                        'message' => "Tidak ditemukan riwayat commit pada branch '{$branch}' di repository '{$repo}'.",
                    ];
                }

                $localSha = $this->getLocalSha();
                $recentCommits = [];

                foreach (array_slice($items, 0, 5) as $index => $item) {
                    $sha = $item['sha'] ?? null;
                    if (! $sha) {
                        continue;
                    }

                    $fullMessage = (string) ($item['commit']['message'] ?? '');
                    $title = trim(Str::before($fullMessage, "\n"));
                    $isCurrent = ! empty($localSha) && (substr($localSha, 0, 7) === substr($sha, 0, 7));

                    $recentCommits[] = [
                        'sha' => $sha,
                        'short_sha' => substr($sha, 0, 7),
                        'title' => $title !== '' ? $title : '(Tanpa pesan commit)',
                        'message' => $fullMessage,
                        'author' => $item['commit']['author']['name'] ?? ($item['author']['login'] ?? 'GitHub User'),
                        'date' => $item['commit']['author']['date'] ?? '',
                        'url' => $item['html_url'] ?? '',
                        'is_current' => $isCurrent,
                        'is_latest' => $index === 0,
                    ];
                }

                $latest = $recentCommits[0];
                $isUpToDate = $latest['is_current'];

                return [
                    'status' => 'success',
                    'repo' => $repo,
                    'branch' => $branch,
                    'commit_sha' => $latest['sha'],
                    'short_sha' => $latest['short_sha'],
                    'local_sha' => $localSha,
                    'short_local_sha' => $localSha ? substr($localSha, 0, 7) : 'Belum Ada',
                    'is_up_to_date' => $isUpToDate,
                    'commit_message' => $latest['message'],
                    'author' => $latest['author'],
                    'date' => $latest['date'],
                    'url' => $latest['url'],
                    'recent_commits' => $recentCommits,
                ];
            }

            if ($response->status() === 401) {
                return [
                    'status' => 'error',
                    'message' => 'Personal Access Token (PAT) GitHub tidak valid atau sudah kedaluwarsa (HTTP 401).',
                ];
            }

            if ($response->status() === 404) {
                return [
                    'status' => 'error',
                    'message' => "Repository '{$repo}' atau branch '{$branch}' tidak ditemukan di GitHub. Pastikan penulisan benar atau masukkan PAT jika repository privat.",
                ];
            }

            if ($response->status() === 403) {
                return [
                    'status' => 'error',
                    'message' => 'Akses GitHub dibatasi (API Rate Limit / Forbidden). Masukkan Personal Access Token yang valid.',
                ];
            }

            return [
                'status' => 'error',
                'message' => 'Gagal terhubung ke GitHub API (HTTP ' . $response->status() . ').',
            ];
        } catch (Exception $e) {
            return [
                'status' => 'error',
                'message' => 'Koneksi ke GitHub gagal: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Tahap 1: Buat Backup Otomatis (Database, Media Public, & .env) melalui BackupService.
     */
    public function createBackup(): array
    {
        DB::disconnect();

        $result = app(BackupService::class)->createBackup('backup_cargo_');

        return [
            'status' => $result['status'] ?? 'success',
            'backup_file' => $result['name'] ?? null,
            'message' => $result['message'] ?? 'Cadangan sistem berhasil dibuat.',
        ];
    }

    /**
     * Tahap 2: Unduh file ZIP paket kode dari GitHub (mendukung branch terbaru maupun commit SHA spesifik untuk rollback).
     */
    public function downloadUpdate(string $repo, string $branch = 'main', ?string $token = null, ?string $commitSha = null): bool
    {
        $repo = $this->normalizeRepo($repo);
        $branch = trim($branch) ?: 'main';
        $commitSha = $commitSha ? trim($commitSha) : null;

        if (! $this->isValidRepoFormat($repo)) {
            throw new Exception("Format repository GitHub tidak valid ('{$repo}').");
        }

        if ($commitSha !== null && ! preg_match('/^[a-f0-9]{7,40}$/i', $commitSha)) {
            throw new Exception('Format Commit SHA target tidak valid.');
        }

        if (File::exists($this->tempZipPath)) {
            File::delete($this->tempZipPath);
        }

        $effectiveToken = $this->getGitHubToken($token);
        $refForApi = $commitSha ?: $branch;

        $codeloadEndpoint = [
            'url' => $commitSha
                ? "https://codeload.github.com/{$repo}/zip/{$commitSha}"
                : "https://codeload.github.com/{$repo}/zip/refs/heads/{$branch}",
            'headers' => ['User-Agent' => 'JeparaCargo-Update-System', 'Cache-Control' => 'no-cache'],
        ];

        $apiEndpoint = [
            'url' => "https://api.github.com/repos/{$repo}/zipball/{$refForApi}",
            'headers' => $this->getHeaders($token),
        ];

        $archiveEndpoint = [
            'url' => $commitSha
                ? "https://github.com/{$repo}/archive/{$commitSha}.zip"
                : "https://github.com/{$repo}/archive/refs/heads/{$branch}.zip",
            'headers' => ['User-Agent' => 'JeparaCargo-Update-System'],
        ];

        // Jika token tersedia (termasuk repo privat), dahulukan GitHub API zipball agar tidak terkena 404 pada codeload publik.
        $endpoints = ! empty($effectiveToken)
            ? [$apiEndpoint, $codeloadEndpoint, $archiveEndpoint]
            : [$codeloadEndpoint, $apiEndpoint, $archiveEndpoint];

        $lastError = null;
        $success = false;

        foreach ($endpoints as $ep) {
            try {
                if (File::exists($this->tempZipPath)) {
                    File::delete($this->tempZipPath);
                }

                $response = $this->httpClient()
                    ->withHeaders($ep['headers'])
                    ->sink($this->tempZipPath)
                    ->timeout(300)
                    ->get($ep['url']);

                if ($response->successful() && File::exists($this->tempZipPath) && File::size($this->tempZipPath) > 1000) {
                    $success = true;
                    break;
                }

                $lastError = 'HTTP ' . $response->status();
            } catch (Exception $e) {
                $lastError = $e->getMessage();
            }
        }

        if (! $success) {
            if (File::exists($this->tempZipPath)) {
                File::delete($this->tempZipPath);
            }
            throw new Exception("Gagal mengunduh paket kode dari GitHub ({$lastError}). Pastikan repository publik atau token GitHub valid.");
        }

        return true;
    }

    /**
     * Tahap 3: Ekstrak, validasi struktur Laravel, dan timpa file kode secara aman.
     *
     * @return array{composer_changed: bool}
     */
    public function extractAndApplyUpdate(): array
    {
        if (! File::exists($this->tempZipPath)) {
            throw new Exception('File ZIP update tidak ditemukan di server.');
        }

        if (! class_exists('ZipArchive')) {
            throw new Exception('Ekstensi ZipArchive PHP tidak aktif di server.');
        }

        $zip = new ZipArchive();
        if ($zip->open($this->tempZipPath) !== true) {
            throw new Exception('Gagal membuka file ZIP pembaruan.');
        }

        $composerLockBefore = File::exists(base_path('composer.lock'))
            ? md5_file(base_path('composer.lock'))
            : null;

        try {
            if (File::exists($this->extractPath)) {
                File::deleteDirectory($this->extractPath);
            }

            $zip->extractTo($this->extractPath);
            $zip->close();

            $extractedFolders = File::directories($this->extractPath);
            if (count($extractedFolders) === 0) {
                throw new Exception('Struktur file ZIP hasil ekstrak tidak valid.');
            }

            $sourcePath = $extractedFolders[0];

            if (! File::exists($sourcePath . '/artisan') || ! File::exists($sourcePath . '/composer.json')) {
                throw new Exception('Arsip ZIP tidak berisi proyek Laravel yang valid (artisan / composer.json tidak ditemukan).');
            }

            $this->copyDirectoryAndReplace($sourcePath, base_path());

            $composerLockAfter = File::exists(base_path('composer.lock'))
                ? md5_file(base_path('composer.lock'))
                : null;

            return [
                'composer_changed' => $composerLockBefore !== null && $composerLockAfter !== null && $composerLockBefore !== $composerLockAfter,
            ];
        } finally {
            if (File::exists($this->extractPath)) {
                File::deleteDirectory($this->extractPath);
            }
            if (File::exists($this->tempZipPath)) {
                File::delete($this->tempZipPath);
            }
        }
    }

    /**
     * Tahap 4: Migrasi database, bersihkan cache, dan simpan SHA commit aktif.
     */
    public function finalizeUpdate(?string $commitSha = null): bool
    {
        Artisan::call('optimize:clear');

        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (Exception $e) {
            Log::error('Gagal menjalankan migrasi database saat pembaruan sistem: ' . $e->getMessage(), [
                'commit_sha' => $commitSha,
            ]);
            throw new Exception('Migrasi database gagal: ' . $e->getMessage(), 0, $e);
        }

        if (! empty($commitSha)) {
            Setting::setPlatformValue('system_current_sha', trim($commitSha));
        }

        return true;
    }

    /**
     * Copy dan replace direktori secara rekursif dengan proteksi file kritis.
     */
    private function copyDirectoryAndReplace(string $source, string $destination): void
    {
        if (! File::exists($destination)) {
            File::makeDirectory($destination, 0755, true);
        }

        $items = new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS);

        foreach ($items as $item) {
            $basename = $item->getBasename();
            $target = $destination . '/' . $basename;

            // PROTEKSI KRITIS 1: JANGAN TIMPA ATAU SENTUH DIREKTORI STORAGE & GIT SERVER
            if (in_array($basename, ['storage', '.git'], true) && $destination === base_path()) {
                continue;
            }

            // PROTEKSI KRITIS 2: JANGAN TIMPA FILE KONFIGURASI ENV LOKAL/HOSTING
            if (in_array($basename, ['.env', '.env.example', '.env.production', '.env.backup'], true)) {
                continue;
            }

            // PROTEKSI KRITIS 3: JANGAN TIMPA FILE DATABASE SQLITE OPERASIONAL
            if (str_ends_with(strtolower($basename), '.sqlite') || $basename === 'database.sqlite') {
                continue;
            }

            // Khusus untuk direktori 'public' di root aplikasi, arahkan ke public_path() jika berbeda
            if ($basename === 'public' && $destination === base_path()) {
                $target = public_path();
            }

            if ($item->isDir()) {
                $this->copyDirectoryAndReplace($item->getPathname(), $target);
            } else {
                File::copy($item->getPathname(), $target);
            }
        }
    }
}
