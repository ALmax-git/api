<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class XConnectSignalReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $signal
     */
    public function __construct(
        private readonly string $recipientChannelId,
        private readonly array $signal,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('xconnect.user.'.$this->recipientChannelId);
    }

    public function broadcastAs(): string
    {
        return 'xconnect.signal';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->signal;
    }
}
