<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserBiometric;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BiometricAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_status_login_and_disable_screen_lock_credential(): void
    {
        $driver = User::factory()->create([
            'name' => 'Supir Kunci Layar',
            'email' => '628123456789@supir.cargo',
            'role' => 'DRIVER_PICKUP',
        ]);

        // Status initially disabled
        $this->actingAs($driver)
            ->getJson('/biometric/status')
            ->assertOk()
            ->assertJson(['enabled' => false]);

        // Register native screen lock credential
        $registerResponse = $this->actingAs($driver)
            ->postJson('/biometric/register', [
                'credential_id' => 'cap-lock-1234567890abcdef',
                'device_name' => 'Android Driver APK',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('credential_id', 'cap-lock-1234567890abcdef');

        $authToken = $registerResponse->json('auth_token');
        $this->assertNotEmpty($authToken);

        $this->actingAs($driver)
            ->getJson('/biometric/status')
            ->assertOk()
            ->assertJson(['enabled' => true]);

        auth()->logout();

        // Login with invalid token fails with 401
        $this->postJson('/biometric/login', [
            'credential_id' => 'cap-lock-1234567890abcdef',
            'auth_token' => 'wrong-token',
        ])->assertUnauthorized();

        // Login with valid screen lock credential succeeds and redirects to driver pickup
        $this->postJson('/biometric/login', [
            'credential_id' => 'cap-lock-1234567890abcdef',
            'auth_token' => $authToken,
        ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('redirect_url', '/supir/pickup');

        $this->assertAuthenticatedAs($driver);

        // Disable screen lock removes database record
        $this->actingAs($driver)
            ->postJson('/biometric/disable')
            ->assertOk();

        $this->assertDatabaseMissing('user_biometrics', ['user_id' => $driver->id]);
    }

    public function test_screen_lock_login_redirects_according_to_user_role(): void
    {
        $roles = [
            'DRIVER_LINTAS' => '/supir/lintas',
            'GUDANG' => '/inbound',
            'ADMIN' => '/dashboard',
        ];

        foreach ($roles as $role => $expectedRedirect) {
            $user = User::factory()->create(['role' => $role]);
            $credentialId = 'cap-lock-'.strtolower($role);
            $token = 'token-'.strtolower($role);

            UserBiometric::create([
                'user_id' => $user->id,
                'credential_id' => $credentialId,
                'auth_token' => $token,
                'device_name' => 'Test Device',
            ]);

            $this->postJson('/biometric/login', [
                'credential_id' => $credentialId,
                'auth_token' => $token,
            ])
                ->assertOk()
                ->assertJsonPath('redirect_url', $expectedRedirect);

            auth()->logout();
        }
    }
}
