<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class XConnectWorkspaceMessageReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<int, string>  $recipientChannelIds
     * @param  array{id: int, sender: array{id: string, uuid: string, name: string}, text: string, content: string, status: string, created_at: string}  $message
     */
    public function __construct(
        private readonly array $recipientChannelIds,
        private readonly array $message,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [];

        foreach (array_unique($this->recipientChannelIds) as $channelId) {
            $channels[] = new PrivateChannel('xconnect.user.'.$channelId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'xconnect.workspace-message';
    }

    /**
     * @return array{id: int, sender: array{id: string, uuid: string, name: string}, text: string, content: string, status: string, created_at: string}
     */
    public function broadcastWith(): array
    {
        return $this->message;
    }
}
