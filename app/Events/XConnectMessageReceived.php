<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class XConnectMessageReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array{id: string, sender: array{id: string, uuid: string, name: string}, text: string, attachments?: array<int, array<string, mixed>>, created_at: string}  $message
     */
    public function __construct(
        private readonly string $recipientChannelId,
        private readonly array $message,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('xconnect.user.'.$this->recipientChannelId);
    }

    public function broadcastAs(): string
    {
        return 'xconnect.message';
    }

    /**
     * @return array{id: string, sender: array{id: string, uuid: string, name: string}, text: string, attachments?: array<int, array<string, mixed>>, created_at: string}
     */
    public function broadcastWith(): array
    {
        return $this->message;
    }
}
