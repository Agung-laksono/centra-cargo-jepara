<?php

namespace App\Events;

use App\Models\Driver;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IndependentDriverRegistered implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $driverId;

    public ?int $userId;

    public string $driverName;

    public string $phone;

    public string $vehicleName;

    public string $role;

    public string $roleLabel;

    public string $kycStatus;

    public string $createdAt;

    public string $timestamp;

    /**
     * Create a new event instance.
     */
    public function __construct(Driver $driver)
    {
        $driver->loadMissing('user');

        $this->driverId = $driver->id;
        $this->userId = $driver->user_id;
        $this->driverName = $driver->name ?: ($driver->user?->name ?? 'Supir Independen');
        $this->phone = $driver->phone_number ?: ($driver->user?->phone ?? '-');
        $this->vehicleName = $driver->vehicle_name ?: 'Armada Standar';
        $this->role = $driver->user?->role ?? 'DRIVER_LINTAS';
        $this->roleLabel = $this->role === 'DRIVER_PICKUP' ? 'Supir Jemput (Lokal)' : 'Supir Pengantaran (Gudang / Konsumen)';
        $this->kycStatus = $driver->kyc_status ?: 'PENDING';
        $this->createdAt = $driver->created_at ? $driver->created_at->format('d/m/Y H:i') : now()->format('d/m/Y H:i');
        $this->timestamp = now()->toIso8601String();
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('expeditions'),
            new Channel('platform'),
        ];
    }

    /**
     * Nama event broadcast untuk client Echo.
     */
    public function broadcastAs(): string
    {
        return 'independent_driver.registered';
    }
}
