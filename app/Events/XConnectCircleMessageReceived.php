<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class XConnectCircleMessageReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param array<string, mixed> $message */
    public function __construct(
        private readonly string $circleUuid,
        private readonly string $recipientUuid,
        private readonly array $message,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('xconnect.circle.'.$this->circleUuid.'.'.$this->recipientUuid);
    }

    public function broadcastAs(): string
    {
        return 'xconnect.circle.message';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->message;
    }
}
