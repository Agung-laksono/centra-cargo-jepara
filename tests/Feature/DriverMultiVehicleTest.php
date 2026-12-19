<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DriverMultiVehicleTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_registration_can_store_primary_and_extra_vehicles(): void
    {
        Storage::fake('public');

        $response = $this->post('/register-driver', [
            'name' => 'Bambang Sudiro Pratama',
            'phone' => '081234567899',
            'nik' => '3320010101900001',
            'ktp_photo' => UploadedFile::fake()->image('ktp.jpg', 800, 500),
            'selfie_photo' => UploadedFile::fake()->image('selfie.jpg', 600, 800),
            'vehicle_name' => 'K 8921 CL - Canter Box',
            'extra_vehicles' => ['K 1122 AB - Grandmax Pick Up', ''],
            'role' => 'DRIVER_LINTAS',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect('/supir/lintas');

        $driver = Driver::where('name', 'Bambang Sudiro Pratama')->firstOrFail();
        $this->assertSame('K 8921 CL - Canter Box', $driver->vehicle_name);

        $vehicles = DriverVehicle::where('driver_id', $driver->id)->orderBy('id')->get();
        $this->assertCount(2, $vehicles);
        $this->assertTrue($vehicles[0]->is_active);
        $this->assertSame('K 8921 CL - Canter Box', $vehicles[0]->name);
        $this->assertFalse($vehicles[1]->is_active);
        $this->assertSame('K 1122 AB - Grandmax Pick Up', $vehicles[1]->name);
    }

    public function test_driver_can_add_switch_and_delete_multiple_vehicles_while_keeping_at_least_one(): void
    {
        $user = User::factory()->create([
            'name' => 'Hendra Wijaya',
            'phone' => '081222333444',
            'role' => 'DRIVER_LINTAS',
        ]);

        $driver = Driver::create([
            'name' => 'Hendra Wijaya',
            'phone_number' => '081222333444',
            'vehicle_name' => 'Fuso Box K 1001 AA',
            'user_id' => $user->id,
        ]);

        // GET syncs initial vehicle lazily
        $this->actingAs($user)
            ->getJson('/api/driver/vehicles')
            ->assertOk()
            ->assertJsonCount(1, 'vehicles')
            ->assertJsonPath('vehicles.0.name', 'Fuso Box K 1001 AA')
            ->assertJsonPath('vehicles.0.is_active', true);

        // Add second vehicle and activate it
        $this->actingAs($user)
            ->postJson('/api/driver/vehicles', [
                'name' => 'L300 Box K 2002 BB',
                'set_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('vehicle_name', 'L300 Box K 2002 BB')
            ->assertJsonCount(2, 'vehicles');

        $driver->refresh();
        $this->assertSame('L300 Box K 2002 BB', $driver->vehicle_name);

        $firstVehicle = DriverVehicle::where('driver_id', $driver->id)
            ->where('name', 'Fuso Box K 1001 AA')
            ->firstOrFail();

        // Switch back to first vehicle
        $this->actingAs($user)
            ->postJson("/api/driver/vehicles/{$firstVehicle->id}/activate")
            ->assertOk()
            ->assertJsonPath('vehicle_name', 'Fuso Box K 1001 AA');

        $driver->refresh();
        $this->assertSame('Fuso Box K 1001 AA', $driver->vehicle_name);

        // Partnerships endpoint also returns vehicles
        $this->actingAs($user)
            ->getJson('/api/driver/partnerships')
            ->assertOk()
            ->assertJsonCount(2, 'vehicles');

        // Delete active first vehicle -> automatically activates second remaining vehicle
        $this->actingAs($user)
            ->deleteJson("/api/driver/vehicles/{$firstVehicle->id}")
            ->assertOk()
            ->assertJsonCount(1, 'vehicles')
            ->assertJsonPath('vehicle_name', 'L300 Box K 2002 BB');

        $lastVehicle = DriverVehicle::where('driver_id', $driver->id)->firstOrFail();

        // Cannot delete the last remaining vehicle
        $this->actingAs($user)
            ->deleteJson("/api/driver/vehicles/{$lastVehicle->id}")
            ->assertStatus(422);
    }

    public function test_claiming_manifest_snapshots_active_vehicle_on_manifest(): void
    {
        $expedition = Expedition::create([
            'name' => 'Jepara Cargo Express',
            'domain_slug' => 'jce-vehicle-test',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'name' => 'Agus Santoso',
            'phone' => '081999888777',
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expedition->id,
        ]);

        $driver = Driver::create([
            'name' => 'Agus Santoso',
            'phone_number' => '081999888777',
            'vehicle_name' => 'Grandmax K 7777 XY',
            'user_id' => $user->id,
            'expedition_id' => $expedition->id,
        ]);

        $secondVehicle = DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'name' => 'CDD Long K 9999 ZZ',
            'is_active' => false,
        ]);

        // Activate second vehicle before claiming manifest
        $this->actingAs($user)
            ->postJson("/api/driver/vehicles/{$secondVehicle->id}/activate")
            ->assertOk();

        $manifest = Manifest::create([
            'expedition_id' => $expedition->id,
            'manifest_type' => 'DELIVERY',
            'magic_link_token' => 'TOKEN_SNAPSHOT_VEHICLE',
            'status' => 'PREPARING',
        ]);

        $this->actingAs($user)
            ->postJson('/api/driver/claim-manifest', [
                'token' => $manifest->magic_link_token,
            ])
            ->assertOk();

        $manifest->refresh();
        $this->assertSame('CDD Long K 9999 ZZ', $manifest->vehicle_name);
    }
}
