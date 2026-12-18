<?php

namespace Tests\Feature;

use App\Models\Expedition;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use App\Services\UpdateService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class SystemUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        return User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);
    }

    public function test_non_super_admin_cannot_access_system_update_endpoints(): void
    {
        $expedition = Expedition::create([
            'name' => 'Ekspedisi Cabang',
            'domain_slug' => 'cabang-test',
            'is_active' => true,
        ]);

        $tenantAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $centralStaff = User::factory()->create([
            'role' => 'GUDANG',
            'expedition_id' => null,
        ]);

        foreach ([$tenantAdmin, $centralStaff] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser)
                ->postJson(route('settings.update.config'), [
                    'repo' => 'owner/repo',
                    'branch' => 'main',
                ])
                ->assertForbidden();

            $this->actingAs($unauthorizedUser)
                ->postJson(route('settings.update.check'), [
                    'repo' => 'owner/repo',
                    'branch' => 'main',
                ])
                ->assertForbidden();

            $this->actingAs($unauthorizedUser)
                ->postJson(route('settings.update.step'), ['step' => 1])
                ->assertForbidden();

            $this->actingAs($unauthorizedUser)
                ->postJson(route('settings.update.emergency-up'))
                ->assertForbidden();
        }
    }

    public function test_super_admin_can_save_normalized_github_config_and_encrypted_token(): void
    {
        $superAdmin = $this->createSuperAdmin();

        $this->actingAs($superAdmin)
            ->postJson(route('settings.update.config'), [
                'repo' => 'https://github.com/Agung-laksono/centra-cargo-jepara.git',
                'branch' => 'main',
                'token' => 'ghp_super_secret_token',
            ])
            ->assertOk()
            ->assertJson([
                'status' => 'success',
                'repo' => 'Agung-laksono/centra-cargo-jepara',
                'branch' => 'main',
                'has_token' => true,
            ]);

        $this->assertSame('Agung-laksono/centra-cargo-jepara', Setting::getPlatformValue('github_repo'));
        $this->assertSame('main', Setting::getPlatformValue('github_branch'));

        $this->actingAs($superAdmin)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('github.repo', 'Agung-laksono/centra-cargo-jepara')
                ->where('github.branch', 'main')
                ->where('github.is_saved', true)
                ->where('github.has_token', true)
            );

        $storedToken = Setting::getPlatformValue('github_token');
        $this->assertNotNull($storedToken);
        $this->assertNotSame('ghp_super_secret_token', $storedToken);
        $this->assertSame('ghp_super_secret_token', Crypt::decryptString($storedToken));

        $this->actingAs($superAdmin)
            ->postJson(route('settings.update.config'), [
                'repo' => 'invalid-repo-only',
                'branch' => 'main',
            ])
            ->assertStatus(422)
            ->assertJson(['status' => 'error']);
    }

    public function test_check_returns_five_commits_marks_current_commit_and_uses_override_token(): void
    {
        $superAdmin = $this->createSuperAdmin();
        Setting::setPlatformValue('system_current_sha', '2222222abcdef1234567890abcdef12345678901');

        $fakeCommits = [];
        for ($i = 1; $i <= 5; $i++) {
            $sha = str_repeat((string) $i, 7) . 'abcdef1234567890abcdef12345678901';
            $fakeCommits[] = [
                'sha' => $sha,
                'html_url' => "https://github.com/Agung-laksono/centra-cargo-jepara/commit/{$sha}",
                'commit' => [
                    'message' => "Commit ke-{$i}\nDetail commit ke-{$i}",
                    'author' => [
                        'name' => 'Agung Laksono',
                        'date' => "2026-12-1{$i}T10:00:00Z",
                    ],
                ],
            ];
        }

        Http::fake([
            'https://api.github.com/repos/Agung-laksono/centra-cargo-jepara/commits*' => Http::response($fakeCommits, 200),
        ]);

        $response = $this->actingAs($superAdmin)
            ->postJson(route('settings.update.check'), [
                'repo' => 'https://github.com/Agung-laksono/centra-cargo-jepara',
                'branch' => 'main',
                'token' => 'ghp_inline_override',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'repo' => 'Agung-laksono/centra-cargo-jepara',
                'short_sha' => '1111111',
                'short_local_sha' => '2222222',
                'is_up_to_date' => false,
                'is_saved' => true,
                'has_token' => true,
            ])
            ->assertJsonCount(5, 'recent_commits');

        // Cek bahwa repo, branch, dan token terenkripsi otomatis tersimpan di database saat check berhasil
        $this->assertSame('Agung-laksono/centra-cargo-jepara', Setting::getPlatformValue('github_repo'));
        $this->assertSame('main', Setting::getPlatformValue('github_branch'));

        $this->actingAs($superAdmin)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('github.repo', 'Agung-laksono/centra-cargo-jepara')
                ->where('github.branch', 'main')
                ->where('github.is_saved', true)
                ->where('github.has_token', true)
            );
        $this->assertSame('ghp_inline_override', Crypt::decryptString((string) Setting::getPlatformValue('github_token')));

        $recentCommits = $response->json('recent_commits');
        $this->assertTrue($recentCommits[0]['is_latest']);
        $this->assertFalse($recentCommits[0]['is_current']);
        $this->assertTrue($recentCommits[1]['is_current']);
        $this->assertSame('Commit ke-2', $recentCommits[1]['title']);

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://api.github.com/repos/Agung-laksono/centra-cargo-jepara/commits')
                && $request->hasHeader('Authorization', 'Bearer ghp_inline_override');
        });
    }

    public function test_check_returns_422_when_github_api_fails(): void
    {
        $superAdmin = $this->createSuperAdmin();

        Http::fake([
            'https://api.github.com/*' => Http::response(['message' => 'Not Found'], 404),
        ]);

        $this->actingAs($superAdmin)
            ->postJson(route('settings.update.check'), [
                'repo' => 'Agung-laksono/tidak-ada',
                'branch' => 'main',
            ])
            ->assertStatus(422)
            ->assertJson([
                'status' => 'error',
            ]);
    }

    public function test_step_2_downloads_exact_commit_sha_for_rollback_with_override_token(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $targetSha = 'abcdef1234567890abcdef1234567890abcdef12';
        $tempZipPath = storage_path('app/temp_update.zip');

        Http::fake([
            "https://api.github.com/repos/Agung-laksono/centra-cargo-jepara/zipball/{$targetSha}" => Http::response(
                str_repeat('ZIPDATA', 300),
                200
            ),
        ]);

        try {
            $this->actingAs($superAdmin)
                ->postJson(route('settings.update.step'), [
                    'step' => 2,
                    'repo' => 'https://github.com/Agung-laksono/centra-cargo-jepara',
                    'branch' => 'main',
                    'token' => 'ghp_step2_token',
                    'commit_sha' => $targetSha,
                ])
                ->assertOk()
                ->assertJson([
                    'status' => 'success',
                    'step' => 2,
                ]);

            $this->assertTrue(File::exists($tempZipPath));

            Http::assertSent(function ($request) use ($targetSha) {
                return $request->url() === "https://api.github.com/repos/Agung-laksono/centra-cargo-jepara/zipball/{$targetSha}"
                    && $request->hasHeader('Authorization', 'Bearer ghp_step2_token');
            });
        } finally {
            if (File::exists($tempZipPath)) {
                File::delete($tempZipPath);
            }
        }
    }

    public function test_step_4_failure_returns_500_preserves_sha_and_disables_maintenance_mode(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $previousSha = '9999999abcdef1234567890abcdef12345678901';
        Setting::setPlatformValue('system_current_sha', $previousSha);

        $mockUpdateService = Mockery::mock(UpdateService::class);
        $mockUpdateService->shouldReceive('finalizeUpdate')
            ->once()
            ->with('1111111abcdef1234567890abcdef12345678901')
            ->andThrow(new Exception('Migrasi database gagal: syntax error'));
        $this->app->instance(UpdateService::class, $mockUpdateService);

        try {
            app(BackupService::class)->enableMaintenanceMode();
            $this->assertTrue(app()->isDownForMaintenance());

            $this->actingAs($superAdmin)
                ->postJson(route('settings.update.step'), [
                    'step' => 4,
                    'commit_sha' => '1111111abcdef1234567890abcdef12345678901',
                ])
                ->assertStatus(500)
                ->assertJson([
                    'status' => 'error',
                    'step' => 4,
                ]);

            $this->assertSame($previousSha, Setting::getPlatformValue('system_current_sha'));
            $this->assertFalse(app()->isDownForMaintenance());
        } finally {
            if (app()->isDownForMaintenance()) {
                Artisan::call('up');
            }
        }
    }

    public function test_emergency_up_disables_maintenance_mode_while_app_is_down(): void
    {
        $superAdmin = $this->createSuperAdmin();

        try {
            app(BackupService::class)->enableMaintenanceMode();
            $this->assertTrue(app()->isDownForMaintenance());

            $this->actingAs($superAdmin)
                ->postJson(route('settings.update.emergency-up'))
                ->assertOk()
                ->assertJson([
                    'status' => 'success',
                ]);

            $this->assertFalse(app()->isDownForMaintenance());
        } finally {
            if (app()->isDownForMaintenance()) {
                Artisan::call('up');
            }
        }
    }
}
