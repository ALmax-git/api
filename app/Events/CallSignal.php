<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use InvalidArgumentException;

/**
 * @deprecated Use XConnectSignalReceived for validated X-Connect sessions.
 */
class CallSignal implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    private readonly string $recipientChannelId;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(private readonly array $data, string|int $to)
    {
        $this->recipientChannelId = is_int($to)
            ? make_uuid((int) $to, 'user')
            : (string) $to;

        if (get_id($this->recipientChannelId, 'user') <= 0) {
            throw new InvalidArgumentException('Call signals require a valid user recipient.');
        }
    }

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
        return $this->data;
    }
}
