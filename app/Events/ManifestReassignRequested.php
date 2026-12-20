<?php

namespace App\Events;

use App\Models\ManifestReassignRequest;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast real-time saat supir mengajukan pengalihan surat jalan ke admin.
 */
class ManifestReassignRequested implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $requestId;

    public int $manifestId;

    public string $manifestType;

    public ?int $expeditionId;

    public string $expeditionName;

    public ?int $fromDriverId;

    public string $fromDriverName;

    public int $toDriverId;

    public string $toDriverName;

    public string $toVehicleName;

    public ?string $reason;

    public string $status;

    public string $timestamp;

    public function __construct(ManifestReassignRequest $reassignRequest)
    {
        $reassignRequest->loadMissing([
            'manifest',
            'expedition',
            'fromDriver' => fn ($q) => $q->withoutGlobalScope('expedition'),
            'toDriver' => fn ($q) => $q->withoutGlobalScope('expedition'),
        ]);

        $this->requestId = $reassignRequest->id;
        $this->manifestId = $reassignRequest->manifest_id;
        $this->manifestType = $reassignRequest->manifest_type ?: ($reassignRequest->manifest?->manifest_type ?? 'DELIVERY');
        $this->expeditionId = $reassignRequest->expedition_id;
        $this->expeditionName = $reassignRequest->expedition?->name ?? 'Agregator Pusat';
        $this->fromDriverId = $reassignRequest->from_driver_id;
        $this->fromDriverName = $reassignRequest->fromDriver?->name ?? 'Supir Sebelumnya';
        $this->toDriverId = $reassignRequest->to_driver_id;
        $this->toDriverName = $reassignRequest->toDriver?->name ?? 'Supir Pengganti';
        $this->toVehicleName = $reassignRequest->toDriver?->vehicle_name ?? '-';
        $this->reason = $reassignRequest->reason;
        $this->status = $reassignRequest->status;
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
        ];

        if ($this->expeditionId) {
            $channels[] = new Channel('expedition.'.$this->expeditionId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'manifest.reassign_requested';
    }
}
