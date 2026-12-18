<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_driver_mobile_logout_redirects_to_app_login(): void
    {
        $user = User::factory()->create(['role' => 'DRIVER_PICKUP']);

        $response = $this->actingAs($user)->post('/logout', ['mobile' => true]);

        $this->assertGuest();
        $response->assertRedirect('/login?mode=app');
    }

    public function test_driver_json_logout_returns_app_login_redirect(): void
    {
        $user = User::factory()->create(['role' => 'DRIVER_LINTAS']);

        $response = $this->actingAs($user)->postJson('/logout', ['mobile' => true]);

        $this->assertGuest();
        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'redirect_url' => route('login', ['mode' => 'app']),
            ]);
    }
}
