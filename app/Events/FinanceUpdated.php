<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class FinanceUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $action;

    public ?int $expeditionId;

    public string $message;

    public string $timestamp;

    /**
     * Create a new event instance.
     */
    public function __construct(string $action, ?int $expeditionId = null, string $message = '')
    {
        $this->action = $action;
        $this->expeditionId = $expeditionId;
        $this->message = $message;
        $this->timestamp = now()->toIso8601String();
    }

    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): array
    {
        $channels = [
            new Channel('finance'),
        ];

        if ($this->expeditionId) {
            $channels[] = new Channel('expedition.'.$this->expeditionId);
        }

        return $channels;
    }

    /**
     * Nama event broadcast untuk client Echo.
     */
    public function broadcastAs(): string
    {
        return 'finance.updated';
    }
}
