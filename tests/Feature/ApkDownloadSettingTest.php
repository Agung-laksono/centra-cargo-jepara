<?php

namespace Tests\Feature;

use App\Models\Expedition;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ApkDownloadSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_update_apk_download_url_and_welcome_uses_it(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $customUrl = 'https://cargo.monggomebel.com/downloads/driver-v2.apk';

        $response = $this
            ->actingAs($superAdmin)
            ->post(route('settings.app.update'), [
                'name' => 'Jepara Cargo Network',
                'tagline' => 'Sistem Ekspedisi',
                'contact' => '08123456789',
                'description' => 'Deskripsi platform',
                'theme' => '#8B5A2B',
                'apk_url' => $customUrl,
            ]);

        $response->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($customUrl, Setting::getPlatformValue('app_apk_url'));

        $this->actingAs($superAdmin)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('app.apk_url', $customUrl)
            );

        auth()->logout();

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Welcome')
                ->where('apkDownloadUrl', $customUrl)
            );

        $this->get(route('download.apk'))
            ->assertRedirect($customUrl);
    }

    public function test_clearing_apk_url_falls_back_to_default_download_route(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        Setting::withoutGlobalScope('expedition')->create([
            'key' => 'app_apk_url',
            'value' => 'https://example.com/old.apk',
            'expedition_id' => null,
        ]);

        $this->actingAs($superAdmin)
            ->post(route('settings.app.update'), [
                'name' => 'Jepara Cargo Network',
                'theme' => '#8B5A2B',
                'apk_url' => '',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull(Setting::getPlatformValue('app_apk_url'));

        auth()->logout();

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Welcome')
                ->where('apkDownloadUrl', route('download.apk'))
            );
    }

    public function test_invalid_apk_url_is_rejected(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $this->actingAs($superAdmin)
            ->post(route('settings.app.update'), [
                'name' => 'Jepara Cargo Network',
                'theme' => '#8B5A2B',
                'apk_url' => 'javascript:alert(1)',
            ])
            ->assertSessionHasErrors('apk_url');
    }

    public function test_tenant_admin_cannot_update_platform_apk_url(): void
    {
        $expedition = Expedition::create([
            'name' => 'Mitra A',
            'domain_slug' => 'mitra-a',
            'is_active' => true,
        ]);

        $tenantAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $this->actingAs($tenantAdmin)
            ->post(route('settings.app.update'), [
                'name' => 'Mitra A',
                'theme' => '#8B5A2B',
                'apk_url' => 'https://example.com/app.apk',
            ])
            ->assertForbidden();
    }

    public function test_download_apk_route_avoids_self_redirect_loop(): void
    {
        Setting::withoutGlobalScope('expedition')->create([
            'key' => 'app_apk_url',
            'value' => '/download-apk',
            'expedition_id' => null,
        ]);

        $response = $this->get(route('download.apk'));

        $this->assertNotSame(route('download.apk'), $response->headers->get('Location'));
    }
}
