<?php

namespace App\Http\Controllers;

use App\Events\ManifestHandshaked;
use App\Events\ManifestReassignRequested;
use App\Events\ManifestReassignStatusUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Manifest;
use App\Models\ManifestReassignRequest;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Mengelola pengajuan pengalihan surat jalan dari supir (Opsi 2) dan persetujuan Admin Ekspedisi.
 */
class ManifestReassignController extends Controller
{
    public function requestReassign(Request $request, DriverOnboardingController $onboarding): JsonResponse
    {
        $request->validate([
            'token' => 'nullable|string|max:255',
            'manifest_id' => 'nullable|integer',
            'reason' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah. Silakan masuk terlebih dahulu.'], 401);
        }

        $manifest = null;
        if ($request->filled('manifest_id')) {
            $manifest = Manifest::withoutGlobalScope('expedition')
                ->with(['expedition', 'driver' => fn ($q) => $q->withoutGlobalScope('expedition')])
                ->find($request->integer('manifest_id'));
        }
        if (! $manifest && $request->filled('token')) {
            $manifest = $onboarding->resolveManifestByScanCode((string) $request->input('token'));
        }

        if (! $manifest) {
            return response()->json([
                'status' => 'error',
                'message' => 'Surat Jalan (Manifest) tidak ditemukan.',
            ], 404);
        }

        $driver = DriverOnboardingController::findDriverForUser($user);
        if (! $driver) {
            $driver = Driver::create([
                'name' => $user->name,
                'phone_number' => $user->phone,
                'vehicle_name' => 'Armada '.$user->name,
                'user_id' => $user->id,
                'expedition_id' => $user->expedition_id,
            ]);
        }

        if ($eligibilityError = $onboarding->validateDriverEligibilityForManifest($driver, $manifest)) {
            return $eligibilityError;
        }

        if (! $manifest->driver_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Surat Jalan ini belum ditugaskan ke supir mana pun. Silakan scan langsung untuk mengambil muatan.',
            ], 422);
        }

        if ((int) $manifest->driver_id === (int) $driver->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Surat Jalan ini sudah ditugaskan kepada Anda.',
            ], 422);
        }

        $reason = trim((string) $request->input('reason', '')) ?: null;

        $existingPending = ManifestReassignRequest::where('manifest_id', $manifest->id)
            ->where('to_driver_id', $driver->id)
            ->where('status', 'PENDING')
            ->latest('id')
            ->first();

        if ($existingPending) {
            if ($reason && $reason !== $existingPending->reason) {
                $existingPending->update(['reason' => $reason]);
            }

            return response()->json([
                'status' => 'success',
                'already_pending' => true,
                'message' => "Permintaan pengalihan Surat Jalan #{$manifest->id} sudah dikirim dan sedang menunggu persetujuan Admin Ekspedisi.",
                'request' => $this->formatRequestItem($existingPending->fresh(['manifest.kolis', 'expedition', 'fromDriver', 'toDriver', 'reviewer'])),
            ]);
        }

        $reassignRequest = ManifestReassignRequest::create([
            'manifest_id' => $manifest->id,
            'expedition_id' => $manifest->expedition_id,
            'manifest_type' => $manifest->manifest_type ?: 'DELIVERY',
            'from_driver_id' => $manifest->driver_id,
            'to_driver_id' => $driver->id,
            'to_user_id' => $user->id,
            'reason' => $reason,
            'status' => 'PENDING',
        ]);

        try {
            broadcast(new ManifestReassignRequested($reassignRequest));
            if ($manifest->expedition_id) {
                $docName = $manifest->manifest_type === 'PICKUP' ? 'Surat Tugas Pickup' : 'Surat Jalan';
                app(FcmService::class)->sendToExpeditionAdmins(
                    $manifest->expedition_id,
                    'Permintaan Pengalihan Surat Jalan',
                    "{$driver->name} mengajukan pengalihan {$docName} #{$manifest->id}.",
                    [
                        'url' => $manifest->manifest_type === 'PICKUP' ? '/pickup' : '/manifest',
                        'type' => 'manifest_reassign_requested',
                        'request_id' => (string) $reassignRequest->id,
                    ]
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Broadcast/FCM ManifestReassignRequested failed: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'already_pending' => false,
            'message' => "Permintaan pengalihan Surat Jalan #{$manifest->id} telah dikirim ke Admin Ekspedisi.",
            'request' => $this->formatRequestItem($reassignRequest->fresh(['manifest.kolis', 'expedition', 'fromDriver', 'toDriver', 'reviewer'])),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (! $this->canManageExpeditionReassign($user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya admin atau staf ekspedisi pemilik surat jalan yang berwenang mengakses pengalihan tugas.',
            ], 403);
        }

        $statusFilter = strtoupper((string) $request->query('status', 'ALL'));
        $typeFilter = strtoupper((string) $request->query('manifest_type', 'ALL'));

        $baseQuery = ManifestReassignRequest::with([
            'manifest' => fn ($q) => $q->withoutGlobalScope('expedition')->withCount('kolis'),
            'expedition',
            'fromDriver' => fn ($q) => $q->withoutGlobalScope('expedition'),
            'toDriver' => fn ($q) => $q->withoutGlobalScope('expedition'),
            'reviewer',
        ])->where('expedition_id', $user->expedition_id);

        if (in_array($typeFilter, ['PICKUP', 'DELIVERY'], true)) {
            $baseQuery->where('manifest_type', $typeFilter);
        }

        $pendingCount = (clone $baseQuery)->where('status', 'PENDING')->count();

        if (in_array($statusFilter, ['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED'], true)) {
            $baseQuery->where('status', $statusFilter);
        }

        $items = $baseQuery
            ->orderByRaw("CASE WHEN status = 'PENDING' THEN 0 ELSE 1 END")
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (ManifestReassignRequest $item) => $this->formatRequestItem($item))
            ->values();

        return response()->json([
            'status' => 'success',
            'pending_count' => $pendingCount,
            'requests' => $items,
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'status' => 'required|in:APPROVED,REJECTED',
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        if (! $this->canManageExpeditionReassign($user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya admin atau staf ekspedisi pemilik surat jalan yang berwenang memproses pengalihan tugas.',
            ], 403);
        }

        $targetStatus = $request->input('status');
        $rejectionReason = trim((string) $request->input('rejection_reason', '')) ?: null;

        try {
            $result = DB::transaction(function () use ($id, $user, $targetStatus, $rejectionReason) {
                $reassignReq = ManifestReassignRequest::whereKey($id)->lockForUpdate()->first();
                if (! $reassignReq) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Permintaan pengalihan tidak ditemukan.'], 404)];
                }

                if ((int) $reassignReq->expedition_id !== (int) $user->expedition_id) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Anda tidak berwenang mengelola permintaan ekspedisi lain.'], 403)];
                }

                if ($reassignReq->status !== 'PENDING') {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Permintaan pengalihan ini sudah diproses sebelumnya.'], 422)];
                }

                $manifest = Manifest::withoutGlobalScope('expedition')
                    ->whereKey($reassignReq->manifest_id)
                    ->lockForUpdate()
                    ->first();

                if (! $manifest) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Surat Jalan terkait sudah tidak ditemukan.'], 404)];
                }

                $fromDriver = $reassignReq->from_driver_id
                    ? Driver::withoutGlobalScope('expedition')->find($reassignReq->from_driver_id)
                    : null;
                $toDriver = Driver::withoutGlobalScope('expedition')->find($reassignReq->to_driver_id);

                if ($targetStatus === 'APPROVED') {
                    if (in_array($manifest->status, ['SELESAI', 'COMPLETED', 'CANCELLED'], true)) {
                        return ['error' => response()->json(['status' => 'error', 'message' => "Surat Jalan #{$manifest->id} sudah selesai atau dibatalkan."], 422)];
                    }

                    if (! $toDriver || $toDriver->isBlocked()) {
                        return ['error' => response()->json(['status' => 'error', 'message' => 'Supir pengaju tidak valid atau sedang diblokir.'], 422)];
                    }

                    $competingPending = $this->applyManifestDriverSwitch(
                        $manifest,
                        $toDriver,
                        $user,
                        $reassignReq->id,
                        'Surat jalan sudah dialihkan ke supir lain oleh admin.',
                        $reassignReq->to_user_id
                    );

                    $reassignReq->update([
                        'status' => 'APPROVED',
                        'reviewed_by' => $user->id,
                        'reviewed_at' => now(),
                        'rejection_reason' => null,
                    ]);

                    return [
                        'reassignReq' => $reassignReq->fresh(['manifest.kolis', 'manifest.driver', 'manifest.expedition', 'expedition', 'fromDriver', 'toDriver', 'reviewer']),
                        'manifest' => $manifest->fresh(['driver', 'expedition']),
                        'fromDriver' => $fromDriver,
                        'toDriver' => $toDriver,
                        'competing' => $competingPending,
                    ];
                }

                $reassignReq->update([
                    'status' => 'REJECTED',
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'rejection_reason' => $rejectionReason,
                ]);

                return [
                    'reassignReq' => $reassignReq->fresh(['manifest.kolis', 'manifest.driver', 'manifest.expedition', 'expedition', 'fromDriver', 'toDriver', 'reviewer']),
                    'manifest' => $manifest,
                    'fromDriver' => $fromDriver,
                    'toDriver' => $toDriver,
                    'competing' => collect(),
                ];
            });
        } catch (\Throwable $e) {
            Log::error('Update manifest reassign status failed: '.$e->getMessage());

            return response()->json(['status' => 'error', 'message' => 'Terjadi kesalahan saat memproses pengalihan surat jalan.'], 500);
        }

        if (isset($result['error'])) {
            return $result['error'];
        }

        /** @var ManifestReassignRequest $updatedReq */
        $updatedReq = $result['reassignReq'];
        /** @var Manifest $manifest */
        $manifest = $result['manifest'];
        /** @var ?Driver $fromDriver */
        $fromDriver = $result['fromDriver'];
        /** @var ?Driver $toDriver */
        $toDriver = $result['toDriver'];

        try {
            broadcast(new ManifestReassignStatusUpdated($updatedReq));

            if ($targetStatus === 'APPROVED') {
                $this->notifyApprovedReassignment($manifest, $fromDriver, $toDriver, $result['competing']);
            } elseif ($toDriver) {
                $docName = $manifest->manifest_type === 'PICKUP' ? 'Surat Tugas Pickup' : 'Surat Jalan';
                app(FcmService::class)->sendToDriver(
                    $toDriver,
                    'Pengalihan Surat Jalan Ditolak',
                    "Permintaan pengalihan {$docName} #{$manifest->id} ditolak admin.",
                    ['url' => $manifest->manifest_type === 'PICKUP' ? '/supir/pickup' : '/supir/lintas', 'type' => 'manifest_reassign_rejected']
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Broadcast/FCM ManifestReassignStatusUpdated failed: '.$e->getMessage());
        }

        $actionLabel = $targetStatus === 'APPROVED' ? 'disetujui dan dialihkan' : 'ditolak';

        return response()->json([
            'status' => 'success',
            'message' => "Permintaan pengalihan Surat Jalan #{$manifest->id} berhasil {$actionLabel}.",
            'request' => $this->formatRequestItem($updatedReq),
        ]);
    }

    /**
     * Pengalihan langsung oleh admin ekspedisi dari card manifest tanpa menunggu scan supir.
     */
    public function reassignDirect(Request $request, int $manifestId): JsonResponse
    {
        $request->validate([
            'driver_id' => 'required|integer|exists:drivers,id',
            'reason' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        if (! $this->canManageExpeditionReassign($user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya admin atau staf ekspedisi pemilik surat jalan yang berwenang mengalihkan tugas supir.',
            ], 403);
        }

        $toDriverId = $request->integer('driver_id');
        $reason = trim((string) $request->input('reason', '')) ?: 'Dialihkan langsung oleh admin ekspedisi.';

        try {
            $result = DB::transaction(function () use ($manifestId, $toDriverId, $reason, $user) {
                $manifest = Manifest::withoutGlobalScope('expedition')
                    ->whereKey($manifestId)
                    ->lockForUpdate()
                    ->first();

                if (! $manifest) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Surat Jalan tidak ditemukan.'], 404)];
                }

                if ((int) $manifest->expedition_id !== (int) $user->expedition_id) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Anda tidak berwenang mengalihkan surat jalan ekspedisi lain.'], 403)];
                }

                if (in_array($manifest->status, ['SELESAI', 'COMPLETED', 'CANCELLED'], true)) {
                    return ['error' => response()->json(['status' => 'error', 'message' => "Surat Jalan #{$manifest->id} sudah selesai atau dibatalkan."], 422)];
                }

                $assignableIds = DriverOnboardingController::getAssignableDriversForUser($user)->pluck('id')->all();
                if (! in_array($toDriverId, $assignableIds, true)) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Supir tujuan tidak terdaftar atau tidak aktif di ekspedisi Anda.'], 422)];
                }

                if ($manifest->driver_id && (int) $manifest->driver_id === $toDriverId) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Supir tersebut sudah ditugaskan pada surat jalan ini.'], 422)];
                }

                $fromDriver = $manifest->driver_id
                    ? Driver::withoutGlobalScope('expedition')->find($manifest->driver_id)
                    : null;
                $toDriver = Driver::withoutGlobalScope('expedition')->find($toDriverId);

                if (! $toDriver || $toDriver->isBlocked()) {
                    return ['error' => response()->json(['status' => 'error', 'message' => 'Supir tujuan tidak valid atau sedang diblokir.'], 422)];
                }

                $matchingPending = ManifestReassignRequest::where('manifest_id', $manifest->id)
                    ->where('to_driver_id', $toDriver->id)
                    ->where('status', 'PENDING')
                    ->latest('id')
                    ->first();

                $competingPending = $this->applyManifestDriverSwitch(
                    $manifest,
                    $toDriver,
                    $user,
                    $matchingPending?->id,
                    'Surat jalan dialihkan langsung oleh admin ke supir lain.',
                    $toDriver->user_id
                );

                if ($matchingPending) {
                    $matchingPending->update([
                        'status' => 'APPROVED',
                        'reviewed_by' => $user->id,
                        'reviewed_at' => now(),
                        'rejection_reason' => null,
                    ]);
                    $auditRecord = $matchingPending;
                } else {
                    $auditRecord = ManifestReassignRequest::create([
                        'manifest_id' => $manifest->id,
                        'expedition_id' => $manifest->expedition_id,
                        'manifest_type' => $manifest->manifest_type ?: 'DELIVERY',
                        'from_driver_id' => $fromDriver?->id,
                        'to_driver_id' => $toDriver->id,
                        'to_user_id' => $toDriver->user_id,
                        'reason' => $reason,
                        'status' => 'APPROVED',
                        'reviewed_by' => $user->id,
                        'reviewed_at' => now(),
                    ]);
                }

                return [
                    'manifest' => $manifest->fresh(['driver', 'expedition']),
                    'fromDriver' => $fromDriver,
                    'toDriver' => $toDriver,
                    'competing' => $competingPending,
                    'auditRecord' => $auditRecord->fresh(['manifest.kolis', 'manifest.driver', 'manifest.expedition', 'expedition', 'fromDriver', 'toDriver', 'reviewer']),
                    'hadMatchingPending' => $matchingPending !== null,
                ];
            });
        } catch (\Throwable $e) {
            Log::error('Direct manifest reassign failed: '.$e->getMessage());

            return response()->json(['status' => 'error', 'message' => 'Terjadi kesalahan saat mengalihkan tugas supir.'], 500);
        }

        if (isset($result['error'])) {
            return $result['error'];
        }

        /** @var Manifest $manifest */
        $manifest = $result['manifest'];
        /** @var ?Driver $fromDriver */
        $fromDriver = $result['fromDriver'];
        /** @var Driver $toDriver */
        $toDriver = $result['toDriver'];

        try {
            if ($result['hadMatchingPending']) {
                broadcast(new ManifestReassignStatusUpdated($result['auditRecord']));
            }
            $this->notifyApprovedReassignment($manifest, $fromDriver, $toDriver, $result['competing']);
        } catch (\Throwable $e) {
            Log::warning('Broadcast/FCM direct manifest reassign failed: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'message' => "Tugas Surat Jalan #{$manifest->id} berhasil dialihkan ke {$toDriver->name}.",
            'manifest' => [
                'id' => $manifest->id,
                'driver_id' => $toDriver->id,
                'driver_name' => $toDriver->name,
                'vehicle_name' => $manifest->vehicle_name ?: ($toDriver->vehicle_name ?: '-'),
                'status' => $manifest->status,
            ],
        ]);
    }

    /**
     * Format antrean pengajuan pengalihan PENDING untuk disematkan pada card manifest.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function formatPendingRequestsForManifest(Manifest $manifest): array
    {
        $items = $manifest->relationLoaded('pendingReassignRequests')
            ? $manifest->pendingReassignRequests
            : $manifest->pendingReassignRequests()->with(['fromDriver', 'toDriver'])->get();

        return $items->map(fn (ManifestReassignRequest $item) => [
            'id' => $item->id,
            'from_driver_name' => $item->fromDriver?->name ?? 'Supir Sebelumnya',
            'to_driver_id' => $item->to_driver_id,
            'to_driver_name' => $item->toDriver?->name ?? 'Supir Pengganti',
            'to_vehicle_name' => $item->toDriver?->vehicle_name ?? '-',
            'reason' => $item->reason,
            'created_at' => $item->created_at?->format('d/m/Y H:i'),
            'created_human' => $item->created_at?->diffForHumans(),
        ])->values()->all();
    }

    /**
     * @return Collection<int, ManifestReassignRequest>
     */
    private function applyManifestDriverSwitch(
        Manifest $manifest,
        Driver $toDriver,
        User $reviewer,
        ?int $excludeRequestId,
        string $competingRejectionReason,
        ?int $fallbackUserId = null
    ): Collection {
        $toDriver->syncInitialVehicle();

        $manifest->driver_id = $toDriver->id;
        $manifest->vehicle_name = $toDriver->vehicle_name ?: $manifest->vehicle_name;
        if (in_array($manifest->status, ['DRAFT', 'PREPARING', 'PENDING', 'STANDBY'], true)) {
            $manifest->status = 'IN_TRANSIT';
        }
        $manifest->save();

        if ($manifest->expedition_id) {
            DriverExpedition::firstOrCreate(
                [
                    'driver_id' => $toDriver->id,
                    'expedition_id' => $manifest->expedition_id,
                ],
                [
                    'user_id' => $toDriver->user_id ?: $fallbackUserId,
                    'role' => $manifest->manifest_type === 'PICKUP' ? 'DRIVER_PICKUP' : 'DRIVER_LINTAS',
                    'status' => 'ACTIVE',
                    'partnered_at' => now(),
                ]
            );
        }

        $competingQuery = ManifestReassignRequest::where('manifest_id', $manifest->id)
            ->where('status', 'PENDING');

        if ($excludeRequestId !== null) {
            $competingQuery->where('id', '!=', $excludeRequestId);
        }

        $competingPending = $competingQuery->get();

        foreach ($competingPending as $comp) {
            $comp->update([
                'status' => 'REJECTED',
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'rejection_reason' => $competingRejectionReason,
            ]);
        }

        return $competingPending;
    }

    private function notifyApprovedReassignment(
        Manifest $manifest,
        ?Driver $fromDriver,
        ?Driver $toDriver,
        Collection $competing
    ): void {
        broadcast(new ManifestHandshaked($manifest));
        foreach ($competing as $comp) {
            broadcast(new ManifestReassignStatusUpdated($comp));
        }

        $docName = $manifest->manifest_type === 'PICKUP' ? 'Surat Tugas Pickup' : 'Surat Jalan';
        $targetUrl = $manifest->manifest_type === 'PICKUP'
            ? '/supir/pickup?token='.$manifest->magic_link_token
            : '/supir/lintas?token='.$manifest->magic_link_token;

        if ($toDriver) {
            app(FcmService::class)->sendToDriver(
                $toDriver,
                'Pengalihan Surat Jalan Disetujui',
                "{$docName} #{$manifest->id} telah dialihkan kepada Anda.",
                ['url' => $targetUrl, 'type' => 'manifest_reassign_approved']
            );
        }

        if ($fromDriver && (int) $fromDriver->id !== (int) ($toDriver?->id ?? 0)) {
            app(FcmService::class)->sendToDriver(
                $fromDriver,
                'Surat Jalan Dialihkan Admin',
                "{$docName} #{$manifest->id} dialihkan admin ke ".($toDriver?->name ?? 'supir pengganti').'.',
                ['url' => $manifest->manifest_type === 'PICKUP' ? '/supir/pickup' : '/supir/lintas', 'type' => 'manifest_reassigned_away']
            );
        }
    }

    private function canManageExpeditionReassign(?User $user): bool
    {
        return $user !== null
            && $user->expedition_id !== null
            && ! in_array($user->role, ['DRIVER_PICKUP', 'DRIVER_LINTAS'], true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatRequestItem(ManifestReassignRequest $item): array
    {
        $manifest = $item->manifest;
        $koliCount = $manifest?->kolis_count ?? ($manifest?->relationLoaded('kolis') ? $manifest->kolis->count() : 0);

        return [
            'id' => $item->id,
            'manifest_id' => $item->manifest_id,
            'manifest_code' => ($item->manifest_type === 'PICKUP' ? 'PICKUP-' : 'MANIFEST-').str_pad((string) $item->manifest_id, 4, '0', STR_PAD_LEFT),
            'manifest_type' => $item->manifest_type,
            'manifest_status' => $manifest?->status,
            'koli_count' => (int) $koliCount,
            'expedition_id' => $item->expedition_id,
            'expedition_name' => $item->expedition?->name ?? 'Agregator Pusat',
            'from_driver_id' => $item->from_driver_id,
            'from_driver_name' => $item->fromDriver?->name ?? 'Supir Sebelumnya',
            'from_driver_phone' => $item->fromDriver?->phone_number,
            'from_vehicle_name' => $item->fromDriver?->vehicle_name ?? '-',
            'to_driver_id' => $item->to_driver_id,
            'to_driver_name' => $item->toDriver?->name ?? 'Supir Pengganti',
            'to_driver_phone' => $item->toDriver?->phone_number,
            'to_vehicle_name' => $item->toDriver?->vehicle_name ?? '-',
            'reason' => $item->reason,
            'status' => $item->status,
            'rejection_reason' => $item->rejection_reason,
            'reviewer_name' => $item->reviewer?->name,
            'reviewed_at' => $item->reviewed_at?->format('d/m/Y H:i'),
            'created_at' => $item->created_at?->format('d/m/Y H:i'),
            'created_human' => $item->created_at?->diffForHumans(),
        ];
    }
}
