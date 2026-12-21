<?php

namespace Tests\Feature;

use App\Events\ManifestHandshaked;
use App\Events\ManifestReassignRequested;
use App\Events\ManifestReassignStatusUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Expedition;
use App\Models\Manifest;
use App\Models\ManifestReassignRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ManifestReassignApprovalTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{expedition: Expedition, admin: User, driverA: Driver, userA: User, driverB: Driver, userB: User}
     */
    private function createFixtures(): array
    {
        $expedition = Expedition::create([
            'name' => 'Jepara Cargo Express',
            'domain_slug' => 'jepara-cargo-reassign-test',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'name' => 'Admin Ekspedisi',
            'role' => 'ADMIN',
            'expedition_id' => $expedition->id,
        ]);

        $userA = User::factory()->create([
            'name' => 'Supir A',
            'phone' => '081111110001',
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expedition->id,
        ]);

        $driverA = Driver::create([
            'name' => 'Supir A',
            'phone_number' => '081111110001',
            'vehicle_name' => 'Truk A - K 1111 AA',
            'kyc_status' => 'VERIFIED',
            'user_id' => $userA->id,
            'expedition_id' => $expedition->id,
        ]);

        DriverExpedition::create([
            'driver_id' => $driverA->id,
            'user_id' => $userA->id,
            'expedition_id' => $expedition->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
            'partnered_at' => now(),
        ]);

        $userB = User::factory()->create([
            'name' => 'Supir B',
            'phone' => '081111110002',
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $expedition->id,
        ]);

        $driverB = Driver::create([
            'name' => 'Supir B',
            'phone_number' => '081111110002',
            'vehicle_name' => 'Truk B - K 2222 BB',
            'kyc_status' => 'VERIFIED',
            'user_id' => $userB->id,
            'expedition_id' => $expedition->id,
        ]);

        DriverExpedition::create([
            'driver_id' => $driverB->id,
            'user_id' => $userB->id,
            'expedition_id' => $expedition->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
            'partnered_at' => now(),
        ]);

        return compact('expedition', 'admin', 'driverA', 'userA', 'driverB', 'userB');
    }

    public function test_unassigned_manifest_can_be_claimed_directly_then_blocks_other_driver_even_with_force_reassign(): void
    {
        $f = $this->createFixtures();

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'magic_link_token' => 'TOKEN-UNASSIGNED-001',
            'status' => 'PREPARING',
        ]);

        // Supir A mengklaim surat jalan kosong -> berhasil & berubah menjadi IN_TRANSIT
        $this->actingAs($f['userA'])
            ->postJson('/api/driver/claim-manifest', ['token' => 'TOKEN-UNASSIGNED-001'])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $manifest->refresh();
        $this->assertSame($f['driverA']->id, $manifest->driver_id);
        $this->assertSame('IN_TRANSIT', $manifest->status);

        // Supir B mencoba scan ulang (bahkan bila mengirim force_reassign: true) -> tetap diblokir
        $this->actingAs($f['userB'])
            ->postJson('/api/driver/claim-manifest', [
                'token' => 'TOKEN-UNASSIGNED-001',
                'force_reassign' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'requires_admin_approval')
            ->assertJsonPath('is_in_transit', true)
            ->assertJsonPath('current_driver.name', 'Supir A');

        $manifest->refresh();
        $this->assertSame($f['driverA']->id, $manifest->driver_id);
    }

    public function test_driver_b_can_request_reassignment_and_admin_can_approve_with_competing_requests_rejected(): void
    {
        Event::fake([
            ManifestReassignRequested::class,
            ManifestReassignStatusUpdated::class,
            ManifestHandshaked::class,
        ]);

        $f = $this->createFixtures();

        $userC = User::factory()->create([
            'name' => 'Supir C',
            'phone' => '081111110003',
            'role' => 'DRIVER_LINTAS',
            'expedition_id' => $f['expedition']->id,
        ]);
        $driverC = Driver::create([
            'name' => 'Supir C',
            'phone_number' => '081111110003',
            'vehicle_name' => 'Truk C - K 3333 CC',
            'kyc_status' => 'VERIFIED',
            'user_id' => $userC->id,
            'expedition_id' => $f['expedition']->id,
        ]);
        DriverExpedition::create([
            'driver_id' => $driverC->id,
            'user_id' => $userC->id,
            'expedition_id' => $f['expedition']->id,
            'role' => 'DRIVER_LINTAS',
            'status' => 'ACTIVE',
            'partnered_at' => now(),
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driverA']->id,
            'vehicle_name' => $f['driverA']->vehicle_name,
            'magic_link_token' => 'TOKEN-TRANSIT-002',
            'status' => 'IN_TRANSIT',
        ]);

        // Supir B mengajukan pengalihan ke Admin
        $resB = $this->actingAs($f['userB'])
            ->postJson('/api/driver/request-manifest-reassign', [
                'manifest_id' => $manifest->id,
                'reason' => 'Estafet muatan di Semarang',
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('request.status', 'PENDING');

        $reqBId = $resB->json('request.id');

        Event::assertDispatched(ManifestReassignRequested::class);

        // Scan ulang oleh Supir B sekarang membawa informasi pending_request
        $this->actingAs($f['userB'])
            ->postJson('/api/driver/claim-manifest', ['token' => 'TOKEN-TRANSIT-002'])
            ->assertOk()
            ->assertJsonPath('status', 'requires_admin_approval')
            ->assertJsonPath('pending_request.id', $reqBId)
            ->assertJsonPath('pending_request.status', 'PENDING');

        // Pengajuan ulang oleh Supir B bersifat idempoten
        $this->actingAs($f['userB'])
            ->postJson('/api/driver/request-manifest-reassign', [
                'manifest_id' => $manifest->id,
                'reason' => 'Estafet muatan di Semarang (update)',
            ])
            ->assertOk()
            ->assertJsonPath('already_pending', true);

        $this->assertSame(1, ManifestReassignRequest::where('manifest_id', $manifest->id)->where('to_driver_id', $f['driverB']->id)->count());

        // Supir C juga ikut mengajukan permintaan
        $resC = $this->actingAs($userC)
            ->postJson('/api/driver/request-manifest-reassign', [
                'manifest_id' => $manifest->id,
                'reason' => 'Alternatif armada C',
            ])
            ->assertCreated();
        $reqCId = $resC->json('request.id');

        // Admin ekspedisi lain dilarang memproses
        $otherExpedition = Expedition::create([
            'name' => 'Ekspedisi Lain',
            'domain_slug' => 'other-exp-reassign',
            'is_active' => true,
        ]);
        $otherAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $otherExpedition->id,
        ]);
        $this->actingAs($otherAdmin)
            ->postJson("/api/expedition/manifest-reassign-requests/{$reqBId}/status", ['status' => 'APPROVED'])
            ->assertForbidden();

        // Admin ekspedisi pemilik melihat daftar permintaan
        $this->actingAs($f['admin'])
            ->getJson('/api/expedition/manifest-reassign-requests')
            ->assertOk()
            ->assertJsonPath('pending_count', 2);

        // Admin menyetujui permintaan Supir B
        $this->actingAs($f['admin'])
            ->postJson("/api/expedition/manifest-reassign-requests/{$reqBId}/status", [
                'status' => 'APPROVED',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('request.status', 'APPROVED');

        Event::assertDispatched(ManifestHandshaked::class);
        Event::assertDispatched(ManifestReassignStatusUpdated::class);

        $manifest->refresh();
        $this->assertSame($f['driverB']->id, $manifest->driver_id);
        $this->assertSame($f['driverB']->vehicle_name, $manifest->vehicle_name);

        // Permintaan Supir C otomatis ditolak
        $this->assertSame('REJECTED', ManifestReassignRequest::find($reqCId)?->status);
    }

    public function test_admin_can_reject_reassignment_request_without_changing_driver(): void
    {
        Event::fake([ManifestReassignStatusUpdated::class]);

        $f = $this->createFixtures();

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'PICKUP',
            'driver_id' => $f['driverA']->id,
            'vehicle_name' => $f['driverA']->vehicle_name,
            'magic_link_token' => 'TOKEN-PICKUP-003',
            'status' => 'IN_TRANSIT',
        ]);

        $reqRes = $this->actingAs($f['userB'])
            ->postJson('/api/driver/request-manifest-reassign', [
                'token' => 'TOKEN-PICKUP-003',
                'reason' => 'Ingin ambil alih pickup',
            ])
            ->assertCreated();

        $reqId = $reqRes->json('request.id');

        $this->actingAs($f['admin'])
            ->postJson("/api/expedition/manifest-reassign-requests/{$reqId}/status", [
                'status' => 'REJECTED',
                'rejection_reason' => 'Tugas tetap dipegang Supir A',
            ])
            ->assertOk()
            ->assertJsonPath('request.status', 'REJECTED')
            ->assertJsonPath('request.rejection_reason', 'Tugas tetap dipegang Supir A');

        $manifest->refresh();
        $this->assertSame($f['driverA']->id, $manifest->driver_id);
        Event::assertDispatched(ManifestReassignStatusUpdated::class);
    }

    public function test_super_admin_cannot_view_or_process_expedition_reassignment_and_receives_no_badge_or_broadcast(): void
    {
        $f = $this->createFixtures();

        $superAdmin = User::factory()->create([
            'name' => 'Super Admin Pusat',
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driverA']->id,
            'vehicle_name' => $f['driverA']->vehicle_name,
            'magic_link_token' => 'TOKEN-SUPERADMIN-BLOCK',
            'status' => 'IN_TRANSIT',
        ]);

        $reassignRequest = ManifestReassignRequest::create([
            'manifest_id' => $manifest->id,
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'from_driver_id' => $f['driverA']->id,
            'to_driver_id' => $f['driverB']->id,
            'to_user_id' => $f['userB']->id,
            'reason' => 'Pengalihan lintas kota',
            'status' => 'PENDING',
        ]);

        $this->actingAs($superAdmin)
            ->getJson('/api/expedition/manifest-reassign-requests')
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->postJson("/api/expedition/manifest-reassign-requests/{$reassignRequest->id}/status", [
                'status' => 'APPROVED',
            ])
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.is_super_admin', true)
                ->where('auth.pending_manifest_reassign_count', 0)
            );

        $this->actingAs($f['admin'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.is_super_admin', false)
                ->where('auth.pending_manifest_reassign_count', 1)
            );

        $requestedChannels = array_map(
            fn ($ch) => $ch->name,
            (new ManifestReassignRequested($reassignRequest))->broadcastOn()
        );
        $updatedChannels = array_map(
            fn ($ch) => $ch->name,
            (new ManifestReassignStatusUpdated($reassignRequest))->broadcastOn()
        );

        $this->assertNotContains('expeditions', $requestedChannels);
        $this->assertContains('expedition.'.$f['expedition']->id, $requestedChannels);
        $this->assertNotContains('expeditions', $updatedChannels);
        $this->assertContains('expedition.'.$f['expedition']->id, $updatedChannels);
    }

    public function test_expedition_admin_can_reassign_directly_from_manifest_card_and_pages_include_card_payload(): void
    {
        Event::fake([ManifestHandshaked::class, ManifestReassignStatusUpdated::class]);

        $f = $this->createFixtures();

        $manifest = Manifest::create([
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'driver_id' => $f['driverA']->id,
            'vehicle_name' => $f['driverA']->vehicle_name,
            'magic_link_token' => 'TOKEN-DIRECT-CARD-001',
            'status' => 'IN_TRANSIT',
        ]);

        ManifestReassignRequest::create([
            'manifest_id' => $manifest->id,
            'expedition_id' => $f['expedition']->id,
            'manifest_type' => 'DELIVERY',
            'from_driver_id' => $f['driverA']->id,
            'to_driver_id' => $f['driverB']->id,
            'to_user_id' => $f['userB']->id,
            'reason' => 'Estafet luar kota',
            'status' => 'PENDING',
        ]);

        $superAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => null,
        ]);

        $otherExpedition = Expedition::create([
            'name' => 'Ekspedisi Sebelah',
            'domain_slug' => 'exp-sebelah-direct',
            'is_active' => true,
        ]);
        $otherAdmin = User::factory()->create([
            'role' => 'ADMIN',
            'expedition_id' => $otherExpedition->id,
        ]);

        // Halaman /manifest menyertakan pending_reassign_requests & can_reassign pada card manifest
        $this->actingAs($f['admin'])
            ->get('/manifest')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manifest')
                ->where('manifests.0.id', $manifest->id)
                ->where('manifests.0.driver_id', $f['driverA']->id)
                ->where('manifests.0.can_reassign', true)
                ->where('manifests.0.pending_reassign_requests.0.to_driver_name', $f['driverB']->name)
            );

        // Super Admin tidak boleh mengalihkan tugas supir secara langsung
        $this->actingAs($superAdmin)
            ->postJson("/api/expedition/manifests/{$manifest->id}/reassign", [
                'driver_id' => $f['driverB']->id,
            ])
            ->assertForbidden();

        // Admin ekspedisi lain tidak boleh mengalihkan
        $this->actingAs($otherAdmin)
            ->postJson("/api/expedition/manifests/{$manifest->id}/reassign", [
                'driver_id' => $f['driverB']->id,
            ])
            ->assertForbidden();

        // Admin ekspedisi pemilik mengalihkan langsung ke Supir B dari card manifest
        $this->actingAs($f['admin'])
            ->postJson("/api/expedition/manifests/{$manifest->id}/reassign", [
                'driver_id' => $f['driverB']->id,
                'reason' => 'Alihkan dari card manifest',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('manifest.driver_id', $f['driverB']->id)
            ->assertJsonPath('manifest.driver_name', $f['driverB']->name);

        $manifest->refresh();
        $this->assertSame($f['driverB']->id, $manifest->driver_id);
        $this->assertSame('APPROVED', ManifestReassignRequest::where('manifest_id', $manifest->id)->first()?->status);

        Event::assertDispatched(ManifestHandshaked::class);
        Event::assertDispatched(ManifestReassignStatusUpdated::class);

        // Manifest yang sudah SELESAI tidak bisa dialihkan lagi
        $manifest->update(['status' => 'SELESAI']);
        $this->actingAs($f['admin'])
            ->postJson("/api/expedition/manifests/{$manifest->id}/reassign", [
                'driver_id' => $f['driverA']->id,
            ])
            ->assertStatus(422);
    }
}
