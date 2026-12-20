<?php

namespace App\Events;

use App\Models\Driver;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DriverKycStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $driverId;

    public ?int $userId;

    public string $kycStatus;

    public string $statusLabel;

    public string $message;

    public string $timestamp;

    /**
     * Create a new event instance.
     */
    public function __construct(Driver $driver, ?string $customMessage = null)
    {
        $this->driverId = $driver->id;
        $this->userId = $driver->user_id;
        $this->kycStatus = $driver->kyc_status ?: 'PENDING';

        $labels = [
            'VERIFIED' => 'Terverifikasi',
            'REJECTED' => 'Ditolak',
            'PENDING' => 'Menunggu Verifikasi',
        ];
        $this->statusLabel = $labels[$this->kycStatus] ?? $this->kycStatus;

        $this->message = $customMessage ?: match ($this->kycStatus) {
            'VERIFIED' => 'Selamat! Identitas (KYC) Anda telah diverifikasi oleh Super Admin.',
            'REJECTED' => 'Verifikasi identitas (KYC) Anda ditolak oleh Super Admin.',
            default => 'Status verifikasi identitas (KYC) Anda diperbarui menjadi Menunggu Verifikasi.',
        };

        $this->timestamp = now()->toIso8601String();
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new Channel('driver.'.$this->driverId),
            new Channel('expeditions'),
        ];

        if ($this->userId) {
            $channels[] = new Channel('user.'.$this->userId);
        }

        return $channels;
    }

    /**
     * Nama event broadcast untuk client Echo.
     */
    public function broadcastAs(): string
    {
        return 'driver.kyc_updated';
    }
}
