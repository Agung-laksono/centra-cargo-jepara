<?php

namespace App\Events;

use App\Models\Driver;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DriverBlockStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $driverId;

    public ?int $userId;

    public bool $isBlocked;

    public ?string $blockedReason;

    public ?string $blockedAt;

    public string $message;

    public string $timestamp;

    public function __construct(Driver $driver)
    {
        $this->driverId = $driver->id;
        $this->userId = $driver->user_id;
        $this->isBlocked = (bool) $driver->is_blocked;
        $this->blockedReason = $driver->blocked_reason;
        $this->blockedAt = $driver->blocked_at ? $driver->blocked_at->toIso8601String() : null;
        $this->message = $this->isBlocked
            ? ($this->blockedReason
                ? "Akun supir Anda diblokir: {$this->blockedReason}"
                : 'Akun supir Anda telah diblokir oleh pengelola platform.')
            : 'Pemblokiran akun supir Anda telah dibuka. Anda dapat kembali bertugas.';
        $this->timestamp = now()->toIso8601String();
    }

    /**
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

    public function broadcastAs(): string
    {
        return 'driver.block_updated';
    }
}
