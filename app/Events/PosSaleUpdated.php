<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PosSaleUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public int $clientId,
        public int $saleId,
        public string $status,
        public float $total,
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('pos.client.'.make_uuid($this->clientId, 'client')),
        ];
    }

    public function broadcastAs(): string
    {
        return 'pos.sale.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'sale_id' => $this->saleId,
            'status' => $this->status,
            'total' => $this->total,
            'updated_at' => now()->toIso8601String(),
        ];
    }
}
