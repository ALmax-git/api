<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\XConnectPublicChannelMessage;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OsConnectPublicChannelController extends Controller
{
    private const int MaximumChannelNameLength = 64;

    private const int MaximumMessageLength = 2000;

    private const string ChannelNamePattern = '/\A[A-Za-z0-9][A-Za-z0-9._-]{1,62}[A-Za-z0-9]\z/';

    public function openChannel(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel_name' => $this->channelNameRules(),
        ]);
        $channelName = strtolower($validated['channel_name']);

        return response()->json([
            'data' => $this->channelDescriptor($channelName),
        ]);
    }

    public function sendMessage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel_name' => $this->channelNameRules(),
            'text' => ['required', 'string', 'max:'.self::MaximumMessageLength],
        ]);
        $channelName = strtolower($validated['channel_name']);
        $text = trim($validated['text']);

        if ($text === '') {
            throw ValidationException::withMessages([
                'text' => ['Write a message before sending.'],
            ]);
        }

        /** @var array{id: string, channel_name: string, sender: array{name: string, anonymous: bool}, text: string, created_at: string} $message */
        $message = [
            'id' => (string) Str::uuid(),
            'channel_name' => $channelName,
            'sender' => [
                'name' => 'Anonymous',
                'anonymous' => true,
            ],
            'text' => $text,
            'created_at' => now()->toIso8601String(),
        ];

        event(new XConnectPublicChannelMessage($channelName, $message));

        return response()->json([
            'data' => [
                'message' => $message,
            ],
        ], 202);
    }

    /**
     * @return array<int, string>
     */
    private function channelNameRules(): array
    {
        return [
            'required',
            'string',
            'min:3',
            'max:'.self::MaximumChannelNameLength,
            'regex:'.self::ChannelNamePattern,
        ];
    }

    /**
     * @return array{channel_name: string, realtime_channel: string, event_name: string, visibility: string}
     */
    private function channelDescriptor(string $channelName): array
    {
        return [
            'channel_name' => $channelName,
            'realtime_channel' => 'xconnect.public.'.$channelName,
            'event_name' => '.xconnect.public-message',
            'visibility' => 'public',
        ];
    }
}
