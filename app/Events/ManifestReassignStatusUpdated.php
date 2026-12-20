<?php

namespace App\Events;

use App\Models\ManifestReassignRequest;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast real-time saat admin menyetujui atau menolak pengalihan surat jalan.
 */
class ManifestReassignStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $requestId;

    public int $manifestId;

    public string $manifestType;

    public ?int $expeditionId;

    public ?int $fromDriverId;

    public int $toDriverId;

    public string $toDriverName;

    public ?int $toUserId;

    public string $status;

    public ?string $rejectionReason;

    public string $redirectUrl;

    public string $message;

    public string $timestamp;

    public function __construct(ManifestReassignRequest $reassignRequest)
    {
        $reassignRequest->loadMissing([
            'manifest',
            'fromDriver' => fn ($q) => $q->withoutGlobalScope('expedition'),
            'toDriver' => fn ($q) => $q->withoutGlobalScope('expedition'),
        ]);

        $this->requestId = $reassignRequest->id;
        $this->manifestId = $reassignRequest->manifest_id;
        $this->manifestType = $reassignRequest->manifest_type ?: ($reassignRequest->manifest?->manifest_type ?? 'DELIVERY');
        $this->expeditionId = $reassignRequest->expedition_id;
        $this->fromDriverId = $reassignRequest->from_driver_id;
        $this->toDriverId = $reassignRequest->to_driver_id;
        $this->toDriverName = $reassignRequest->toDriver?->name ?? 'Supir Pengganti';
        $this->toUserId = $reassignRequest->to_user_id;
        $this->status = $reassignRequest->status;
        $this->rejectionReason = $reassignRequest->rejection_reason;

        $token = $reassignRequest->manifest?->magic_link_token;
        $basePath = $this->manifestType === 'PICKUP' ? '/supir/pickup' : '/supir/lintas';
        $this->redirectUrl = $token ? "{$basePath}?token={$token}" : $basePath;

        $docName = $this->manifestType === 'PICKUP' ? 'Surat Tugas Pickup' : 'Surat Jalan';
        $this->message = $this->status === 'APPROVED'
            ? "Admin menyetujui pengalihan {$docName} #{$this->manifestId} ke {$this->toDriverName}."
            : "Permintaan pengalihan {$docName} #{$this->manifestId} ditolak admin."
                .($this->rejectionReason ? " Alasan: {$this->rejectionReason}" : '');
        $this->timestamp = now()->toIso8601String();
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new Channel('expeditions'),
            new Channel('manifests'),
            new Channel('manifest.'.$this->manifestId),
            new Channel('driver.'.$this->toDriverId),
        ];

        if ($this->expeditionId) {
            $channels[] = new Channel('expedition.'.$this->expeditionId);
        }
        if ($this->fromDriverId) {
            $channels[] = new Channel('driver.'.$this->fromDriverId);
        }
        if ($this->toUserId) {
            $channels[] = new Channel('user.'.$this->toUserId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'manifest.reassign_updated';
    }
}
