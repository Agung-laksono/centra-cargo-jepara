<?php

namespace App\Events;

use App\Http\Controllers\DriverOnboardingController;
use App\Models\Driver;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DriverLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $driverId;

    public $driverName;

    public $vehicleName;

    public $avatarUrl;

    public $lat;

    public $lng;

    public $timestamp;

    /**
     * @var array<int, int>
     */
    public array $expeditionIds = [];

    /**
     * Create a new event instance.
     *
     * @param  array<int, int|string>  $expeditionIds
     */
    public function __construct(Driver $driver, $lat, $lng, array $expeditionIds = [])
    {
        $this->driverId = $driver->id;
        $this->driverName = $driver->name;
        $this->vehicleName = $driver->vehicle_name;
        $this->avatarUrl = DriverOnboardingController::resolvePublicPhotoUrl($driver->avatar_path ?: $driver->selfie_photo_path);
        $this->lat = (float) $lat;
        $this->lng = (float) $lng;
        $this->timestamp = now()->toIso8601String();
        $this->expeditionIds = collect($expeditionIds)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): array
    {
        $channels = [
            new Channel('driver-locations'),
            new Channel('driver.'.$this->driverId),
        ];

        foreach ($this->expeditionIds as $expeditionId) {
            $channels[] = new Channel('expedition.'.$expeditionId);
        }

        return $channels;
    }

    /**
     * Nama event broadcast untuk client Echo
     */
    public function broadcastAs(): string
    {
        return 'driver.location.updated';
    }
}
