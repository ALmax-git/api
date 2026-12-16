<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class XConnectPublicChannelMessage implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array{id: string, channel_name: string, sender: array{name: string, anonymous: bool}, text: string, created_at: string}  $message
     */
    public function __construct(
        private readonly string $channelName,
        private readonly array $message,
    ) {}

    public function broadcastOn(): Channel
    {
        return new Channel('xconnect.public.'.$this->channelName);
    }

    public function broadcastAs(): string
    {
        return 'xconnect.public-message';
    }

    /**
     * @return array{id: string, channel_name: string, sender: array{name: string, anonymous: bool}, text: string, created_at: string}
     */
    public function broadcastWith(): array
    {
        return $this->message;
    }
}
