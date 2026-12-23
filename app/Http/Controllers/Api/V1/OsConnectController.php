<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\XConnectMessageReceived;
use App\Events\XConnectSignalReceived;
use App\Events\XConnectWorkspaceMessageReceived;
use App\Http\Controllers\Controller;
use App\Models\ChatAttachment;
use App\Models\Client;
use App\Models\FileShare;
use App\Models\FileSystemItem;
use App\Models\License;
use App\Models\Message;
use App\Models\User;
use App\Models\UserClient;
use App\Models\XConnectCallSession;
use App\Models\XConnectContact;
use App\Models\XConnectGroupCall;
use App\Models\XConnectGroupCallParticipant;
use App\Models\XConnectPresenceSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class OsConnectController extends Controller
{
    private const int PresenceTtlSeconds = 90;

    private const int RingingCallTtlSeconds = 60;

    private const int MaximumPresenceDevices = 5;

    private const int MaximumContacts = 500;

    private const int MaximumCallSignalBytes = 8192;

    public function bootstrap(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $connectionName = (string) config('broadcasting.default', 'reverb');
        if (! in_array($connectionName, ['reverb', 'pusher'], true)) {
            abort(503, 'X-Connect requires a Reverb or Pusher broadcasting connection.');
        }

        $realtime = config("broadcasting.connections.{$connectionName}", []);
        $realtimeOptions = $realtime['options'] ?? [];
        $scheme = strtolower((string) ($realtimeOptions['scheme'] ?? 'https'));
        $cluster = $connectionName === 'pusher'
            ? (string) ($realtimeOptions['cluster'] ?? '')
            : null;
        $host = $connectionName === 'reverb'
            ? (string) ($realtimeOptions['host'] ?? '127.0.0.1')
            : null;
        $port = (int) ($realtimeOptions['port'] ?? 8080);

        if (blank($realtime['key'] ?? null)
            || ($connectionName === 'reverb' && blank($host))
            || ($connectionName === 'pusher' && blank($cluster))) {
            abort(503, 'X-Connect realtime broadcasting is not configured.');
        }

        return response()->json([
            'data' => [
                'user' => [
                    'id' => make_uuid((int) $user->id, 'user'),
                    'uuid' => make_uuid((int) $user->id, 'user'),
                    'name' => $user->name,
                    'phone_number' => $user->phone_number,
                    'phone_dialing_available' => $this->hasVerifiedPhone($user),
                    'phone_unavailable_reason' => $this->hasVerifiedPhone($user)
                        ? null
                        : 'Phone dialing requires a verified phone number. Share your UUID to be reached.',
                ],
                'network' => [
                    'mode' => $this->networkMode($user),
                    'active_client_id' => $user->client_id
                        ? make_uuid((int) $user->client_id, 'client')
                        : null,
                ],
                'presence' => [
                    'ttl' => self::PresenceTtlSeconds,
                    'max_devices' => self::MaximumPresenceDevices,
                ],
                'realtime' => [
                    'broadcaster' => $connectionName,
                    'key' => $realtime['key'] ?? null,
                    'host' => $host,
                    'port' => $port,
                    'scheme' => $scheme,
                    'cluster' => $cluster,
                    'auth_endpoint' => '/api/broadcasting/auth',
                ],
                'ice_servers' => $this->iceServers($user),
            ],
        ]);
    }

    public function setNetworkMode(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:main,private'],
        ]);

        if ($validated['mode'] === 'private' && ! $this->hasClientAccess($user)) {
            throw ValidationException::withMessages([
                'mode' => ['Private Con requires an active workspace.'],
            ]);
        }

        $user->forceFill(['xconnect_network_mode' => $validated['mode']])->save();

        XConnectPresenceSession::query()
            ->where('user_id', $user->id)
            ->where('expires_at', '>', now())
            ->update([
                'network_mode' => $validated['mode'],
                'client_id' => $user->client_id,
                'last_seen_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json(['data' => ['mode' => $validated['mode']]]);
    }

    public function networkSettings(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'data' => [
                'mode' => $this->networkMode($user),
                'private_available' => $this->hasClientAccess($user),
            ],
        ]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'device_id' => ['required', 'uuid'],
            'mode' => ['sometimes', 'string', 'in:main,private'],
        ]);
        $expiresAt = now()->addSeconds(self::PresenceTtlSeconds);

        DB::transaction(function () use ($user, $validated, $expiresAt): void {
            User::query()->lockForUpdate()->findOrFail($user->id);

            XConnectPresenceSession::query()
                ->where('user_id', $user->id)
                ->where('expires_at', '<=', now())
                ->delete();

            $otherActiveDevices = XConnectPresenceSession::query()
                ->where('user_id', $user->id)
                ->where('device_id', '!=', $validated['device_id'])
                ->where('expires_at', '>', now())
                ->count();

            if ($otherActiveDevices >= self::MaximumPresenceDevices) {
                abort(429, 'Too many active X-Connect devices. Sign out on another device and try again.');
            }

            XConnectPresenceSession::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'device_id' => $validated['device_id'],
                ],
                [
                    'network_mode' => $this->networkMode($user),
                    'client_id' => $user->client_id,
                    'last_seen_at' => now(),
                    'expires_at' => $expiresAt,
                ],
            );
        });

        $this->refreshCallsForUser($user);

        return response()->json([
            'data' => [
                'online' => true,
                'expires_at' => $expiresAt->toIso8601String(),
                'ttl' => self::PresenceTtlSeconds,
            ],
        ]);
    }

    public function offline(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'device_id' => ['required', 'uuid'],
        ]);

        /** @var list<XConnectCallSession> $callsToEnd */
        $callsToEnd = DB::transaction(function () use ($user, $validated): array {
            User::query()->lockForUpdate()->findOrFail($user->id);

            XConnectPresenceSession::query()
                ->where('user_id', $user->id)
                ->where('device_id', $validated['device_id'])
                ->delete();

            $hasOtherOnlineDevice = XConnectPresenceSession::query()
                ->where('user_id', $user->id)
                ->where('expires_at', '>', now())
                ->exists();

            if ($hasOtherOnlineDevice) {
                return [];
            }

            $calls = XConnectCallSession::query()
                ->whereIn('status', ['ringing', 'active'])
                ->where(function (Builder $query) use ($user): void {
                    $query->where('caller_id', $user->id)
                        ->orWhere('recipient_id', $user->id);
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($calls as $call) {
                $call->update(['status' => 'ended', 'expires_at' => now()]);
            }

            return $calls->all();
        });

        foreach ($callsToEnd as $call) {
            $this->broadcastCallTermination($call, 'hangup');
        }

        return response()->json(['data' => ['online' => false]]);
    }

    public function contacts(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $contacts = XConnectContact::query()
            ->with('contactUser')
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->limit(self::MaximumContacts)
            ->get();
        $contactUsers = $contacts->pluck('contactUser')->filter(static fn ($contactUser): bool => $contactUser instanceof User);
        $reachability = $this->reachabilityContext($contactUsers);

        return response()->json([
            'data' => $contacts
                ->filter(static fn (XConnectContact $contact): bool => $contact->contactUser instanceof User)
                ->map(function (XConnectContact $contact) use ($user, $reachability): array {
                    /** @var User $contactUser */
                    $contactUser = $contact->contactUser;
                    $contactUserId = (int) $contactUser->id;
                    $clientId = (int) $contactUser->client_id;

                    return [
                        'id' => $contact->id,
                        'user' => $this->serializePerson($contactUser),
                        'reachable' => in_array($contactUserId, $reachability['online_user_ids'], true)
                            && $this->canReceiveFrom(
                                $contactUser,
                                $user,
                                in_array($clientId, $reachability['licensed_client_ids'], true),
                                isset($reachability['client_access_by_user'][$contactUserId][$clientId]),
                            ),
                    ];
                })
                ->values(),
        ]);
    }

    public function explore(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'q' => ['sometimes', 'string', 'max:80'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $search = trim($validated['q'] ?? '');
        $query = User::query()->where('visibility', 'public');

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('username', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query
            ->orderBy('name')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 20))
            ->appends(['q' => $search]);
        $publicUsers = $paginator->getCollection();
        $onlineUserIds = XConnectPresenceSession::query()
            ->whereIn('user_id', $publicUsers->modelKeys())
            ->where('expires_at', '>', now())
            ->distinct()
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $contactIds = XConnectContact::query()
            ->where('user_id', $user->id)
            ->whereIn('contact_user_id', $publicUsers->pluck('id'))
            ->pluck('id', 'contact_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return response()->json([
            'data' => [
                'users' => $publicUsers
                    ->map(function (User $publicUser) use ($user, $onlineUserIds, $contactIds): array {
                        $publicUserId = (int) $publicUser->id;
                        $online = in_array($publicUserId, $onlineUserIds, true);

                        return [
                            'user' => $this->serializePublicPerson($publicUser),
                            'online' => $online,
                            'reachable' => $online,
                            'can_message' => $publicUserId !== (int) $user->id,
                            'contact_id' => $contactIds[$publicUserId] ?? null,
                        ];
                    })
                    ->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function addContact(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
        ]);
        $contactUser = $this->findUserByIdentifier($validated['identifier']);

        if (! $contactUser || (int) $contactUser->id === (int) $user->id) {
            $this->abortUnavailable();
        }

        if (
            XConnectContact::query()->where('user_id', $user->id)->count() >= self::MaximumContacts
            && ! XConnectContact::query()->where('user_id', $user->id)->where('contact_user_id', $contactUser->id)->exists()
        ) {
            abort(422, 'The contact list has reached its limit.');
        }

        $contact = XConnectContact::query()->firstOrCreate([
            'user_id' => $user->id,
            'contact_user_id' => $contactUser->id,
        ]);
        $reachable = $this->isOnline($contactUser)
            && $this->canReceiveFrom($contactUser, $user);

        return response()->json([
            'data' => [
                'id' => $contact->id,
                'user' => $this->serializePerson($contactUser),
                'reachable' => $reachable,
            ],
        ], 201);
    }

    public function removeContact(Request $request, string $contact): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        XConnectContact::query()
            ->where('user_id', $user->id)
            ->whereKey($contact)
            ->firstOrFail()
            ->delete();

        return response()->json([], 204);
    }

    public function resolve(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:160'],
        ]);
        $target = $this->findUserByIdentifier($validated['identifier']);

        if (! $target || (int) $target->id === (int) $user->id) {
            $this->abortUnavailable();
        }

        if (
            $target->visibility !== 'public'
            // && (! $this->isOnline($target) || ! $this->canReceiveFrom($target, $user))
        ) {
            $this->abortUnavailable();
        }

        return response()->json([
            'data' => [
                'user' => $this->serializePerson($target),
                'reachable' => true,
            ],
        ]);
    }

    public function sendDirectMessage(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'recipient' => ['required', 'string', 'max:160'],
            'text' => ['nullable', 'string', 'max:2000'],
            'file_ids' => ['sometimes', 'array', 'max:10'],
            'file_ids.*' => ['required', 'string', 'max:64', 'distinct'],
        ]);
        $recipient = $this->resolvePublicRecipient($validated['recipient'], $user);
        $text = trim((string) ($validated['text'] ?? ''));
        $fileIds = $validated['file_ids'] ?? [];

        if ($text === '' && $fileIds === []) {
            throw ValidationException::withMessages([
                'text' => ['Write a message or attach at least one file.'],
            ]);
        }

        $databaseFileIds = collect($fileIds)
            ->map(fn (string $fileId) => $this->decodeFileSystemItemId($fileId))
            ->unique()
            ->values();
        $files = FileSystemItem::query()
            ->where('owner_id', $user->id)
            ->where('type', 'file')
            ->where('is_hidden', false)
            ->whereIn('disk', ['local', 'public'])
            ->whereNotNull('storage_path')
            ->where('storage_path', '<>', '')
            ->whereIn('id', $databaseFileIds)
            ->get();

        if (
            $files->count() !== $databaseFileIds->count()
            || $files->contains(fn (FileSystemItem $file): bool => ! $this->isDownloadableFile($file))
        ) {
            throw ValidationException::withMessages([
                'file_ids' => ['One or more selected files are unavailable.'],
            ]);
        }

        $message = DB::transaction(function () use ($user, $recipient, $text, $files): Message {
            $message = Message::query()->create([
                'client_id' => null,
                'sender_id' => $user->id,
                'reciever_id' => $recipient->id,
                'status' => 'unread',
                'level' => 'info',
                'content' => $text,
            ]);

            foreach ($files as $file) {
                $attachment = new ChatAttachment;
                $attachment->forceFill([
                    'message_id' => $message->getKey(),
                    'file_system_item_id' => $file->getKey(),
                    'created_by_id' => $user->id,
                ])->save();

                $share = FileShare::query()->firstOrNew([
                    'file_system_item_id' => $file->getKey(),
                    'user_id' => $recipient->id,
                ]);
                $share->permission = 'read';
                $share->expires_at = null;
                $share->share_token ??= Str::random(64);
                $share->save();
            }

            return $message;
        });

        $message->load([
            'sender:id,name,phone_number,phone_verified_at',
            'receiver:id,name,phone_number,phone_verified_at',
            'attachments.file.shares' => fn ($query) => $query->where('user_id', $recipient->id),
        ]);
        $senderMessage = $this->serializeDirectMessage($message, (int) $user->id);
        $recipientMessage = $this->serializeDirectMessage($message, (int) $recipient->id);

        try {
            event(new XConnectMessageReceived(
                make_uuid((int) $recipient->id, 'user'),
                [
                    'id' => $recipientMessage['id'],
                    'sender' => $recipientMessage['sender'],
                    'text' => $recipientMessage['text'],
                    'attachments' => $recipientMessage['attachments'],
                    'created_at' => $recipientMessage['created_at'] ?? now()->toIso8601String(),
                ],
            ));
        } catch (Throwable $exception) {
            Log::warning('X-Connect direct message broadcast failed.', [
                'message_id' => $message->getKey(),
                'exception' => $exception::class,
            ]);
        }

        return response()->json([
            'data' => [
                'message' => $senderMessage,
                'recipient_online' => $this->isOnline($recipient),
                'recipient' => $this->serializePerson($recipient),
            ],
        ], 201);
    }

    public function directConversations(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $latestMessageIds = Message::query()
            ->selectRaw('MAX(id) as latest_message_id')
            ->whereNull('client_id')
            ->whereNull('deleted_at')
            ->whereNotNull('reciever_id')
            ->where(function (Builder $query) use ($user): void {
                $query->where('sender_id', $user->id)
                    ->orWhere('reciever_id', $user->id);
            })
            ->groupByRaw(
                'CASE WHEN sender_id = ? THEN reciever_id ELSE sender_id END',
                [(int) $user->id],
            )
            ->orderByDesc('latest_message_id')
            ->limit(50)
            ->get()
            ->pluck('latest_message_id');
        $messages = Message::query()
            ->select(['id', 'sender_id', 'reciever_id', 'content', 'status', 'created_at'])
            ->whereIn('id', $latestMessageIds)
            ->with([
                'sender:id,name,phone_number,phone_verified_at',
                'receiver:id,name,phone_number,phone_verified_at',
                'attachments.file.shares' => fn ($query) => $query->where('user_id', $user->id),
            ])
            ->orderByDesc('id')
            ->get();
        $conversations = [];

        foreach ($messages as $message) {
            $peer = (int) $message->sender_id === (int) $user->id
                ? $message->receiver
                : $message->sender;

            if (! $peer instanceof User || (int) $peer->id === (int) $user->id) {
                continue;
            }

            $peerId = (int) $peer->id;
            if (isset($conversations[$peerId])) {
                continue;
            }

            $conversations[$peerId] = [
                'peer' => $this->serializePerson($peer),
                'last_message' => $this->serializeDirectMessage($message, (int) $user->id),
            ];

            if (count($conversations) >= 50) {
                break;
            }
        }

        return response()->json([
            'data' => ['conversations' => array_values($conversations)],
        ]);
    }

    public function directConversation(Request $request, string $recipient): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $peer = $this->findUserByIdentifier($recipient);

        if (! $peer || (int) $peer->id === (int) $user->id) {
            $this->abortUnavailable();
        }

        $paginator = Message::query()
            ->whereNull('client_id')
            ->whereNull('deleted_at')
            ->where(function (Builder $query) use ($user, $peer): void {
                $query->where(function (Builder $pair) use ($user, $peer): void {
                    $pair->where('sender_id', $user->id)->where('reciever_id', $peer->id);
                })->orWhere(function (Builder $pair) use ($user, $peer): void {
                    $pair->where('sender_id', $peer->id)->where('reciever_id', $user->id);
                });
            })
            ->with([
                'sender:id,name,phone_number,phone_verified_at',
                'receiver:id,name,phone_number,phone_verified_at',
                'attachments.file.shares' => fn ($query) => $query->where('user_id', $user->id),
            ])
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 50));
        $messages = $paginator->getCollection()
            ->reverse()
            ->values()
            ->map(fn (Message $message): array => $this->serializeDirectMessage($message, (int) $user->id));

        return response()->json([
            'data' => [
                'peer' => $this->serializePerson($peer),
                'messages' => $messages,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function workspaceConversation(Request $request, string $recipient): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $peer = $this->resolveWorkspacePeer($recipient, $user);
        $messages = Message::query()
            ->where('client_id', $user->client_id)
            ->where(function (Builder $query) use ($user, $peer): void {
                $query->where(function (Builder $pair) use ($user, $peer): void {
                    $pair->where('sender_id', $user->id)->where('reciever_id', $peer->id);
                })->orWhere(function (Builder $pair) use ($user, $peer): void {
                    $pair->where('sender_id', $peer->id)->where('reciever_id', $user->id);
                });
            })
            ->with('sender:id,name')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (Message $message): array => $this->serializeWorkspaceMessage($message));

        return response()->json([
            'data' => [
                'peer' => $this->serializePerson($peer),
                'messages' => $messages,
            ],
        ]);
    }

    public function sendWorkspaceMessage(Request $request, string $recipient): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
        ]);
        $peer = $this->resolveWorkspacePeer($recipient, $user);
        $text = trim($validated['text']);

        if ($text === '') {
            throw ValidationException::withMessages(['text' => ['Write a message before sending.']]);
        }

        $message = Message::query()->create([
            'client_id' => $user->client_id,
            'sender_id' => $user->id,
            'reciever_id' => $peer->id,
            'status' => 'unread',
            'level' => 'info',
            'content' => $text,
        ]);
        $serialized = $this->serializeWorkspaceMessage($message->load('sender:id,name'));
        $channelIds = [
            make_uuid((int) $user->id, 'user'),
            make_uuid((int) $peer->id, 'user'),
        ];

        event(new XConnectWorkspaceMessageReceived($channelIds, $serialized));

        return response()->json(['data' => ['message' => $serialized]], 201);
    }

    public function shareableFiles(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = FileSystemItem::query()
            ->where('owner_id', $user->id)
            ->where('type', 'file')
            ->where('is_hidden', false)
            ->whereIn('disk', ['local', 'public'])
            ->whereNotNull('storage_path')
            ->where('storage_path', '<>', '')
            ->orderByDesc('updated_at');

        if (filled($validated['q'] ?? null)) {
            $query->where('name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $validated['q']).'%');
        }

        $files = $query->paginate((int) ($validated['per_page'] ?? 50));
        $availableFiles = $files->getCollection()
            ->filter(fn (FileSystemItem $file): bool => $this->isDownloadableFile($file))
            ->values();

        return response()->json([
            'data' => [
                'files' => $availableFiles->map(fn (FileSystemItem $file): array => [
                    'id' => make_uuid((int) $file->id, 'file_system_item'),
                    'name' => (string) $file->name,
                    'mime_type' => (string) ($file->mime_type ?: 'application/octet-stream'),
                    'size' => (int) $file->size,
                    'size_label' => $this->formatFileSize((int) $file->size),
                    'updated_at' => $file->updated_at?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    public function downloadOwnedFile(Request $request, string $item)
    {
        /** @var User $user */
        $user = $request->user();
        $file = FileSystemItem::query()
            ->where('owner_id', $user->id)
            ->whereKey($this->decodeFileSystemItemId($item))
            ->where('type', 'file')
            ->firstOrFail();
        $path = $this->safeFileStoragePath($file);
        abort_unless(Storage::disk($file->disk)->exists($path), 404);

        return Storage::disk($file->disk)->download($path, Str::ascii($file->name) ?: 'download', [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadSharedFile(Request $request, string $token)
    {
        /** @var User $user */
        $user = $request->user();
        $share = FileShare::query()
            ->where('share_token', $token)
            ->where('user_id', $user->id)
            ->whereIn('permission', ['read', 'write', 'admin'])
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('item')
            ->firstOrFail();
        $file = $share->item;
        abort_unless($file instanceof FileSystemItem && $file->type === 'file', 404);
        $path = $this->safeFileStoragePath($file);
        abort_unless(Storage::disk($file->disk)->exists($path), 404);

        return Storage::disk($file->disk)->download($path, Str::ascii($file->name) ?: 'download', [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function inviteCall(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'recipient' => ['required', 'string', 'max:160'],
            'mode' => ['required', 'string', 'in:audio,video'],
        ]);
        $recipient = $this->resolveReachableUser($validated['recipient'], $user);
        $callerId = (int) $user->id;
        $recipientId = (int) $recipient->id;
        $mode = $validated['mode'];

        /** @var array{call: XConnectCallSession, caller: User, recipient: User} $callContext */
        $callContext = DB::transaction(function () use ($callerId, $recipientId, $mode): array {
            $participants = User::query()
                ->whereIn('id', [$callerId, $recipientId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $caller = $participants->get($callerId);
            $recipient = $participants->get($recipientId);

            if (! ($caller instanceof User) || ! ($recipient instanceof User)) {
                $this->abortUnavailable();
            }

            $activeDirectCalls = XConnectCallSession::query()
                ->whereIn('status', ['ringing', 'active'])
                ->where('expires_at', '>', now())
                ->where(function (Builder $query) use ($caller, $recipient): void {
                    $query->whereIn('caller_id', [$caller->id, $recipient->id])
                        ->orWhereIn('recipient_id', [$caller->id, $recipient->id]);
                })
                ->get(['caller_id', 'recipient_id']);
            $activeGroupParticipantIds = XConnectGroupCallParticipant::query()
                ->whereIn('user_id', [$caller->id, $recipient->id])
                ->whereIn('status', ['invited', 'joined'])
                ->whereHas('groupCall', fn (Builder $query) => $query
                    ->whereIn('status', ['ringing', 'active'])
                    ->where('expires_at', '>', now()))
                ->pluck('user_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $busyUserIds = array_unique([
                ...$activeDirectCalls->flatMap(fn (XConnectCallSession $activeCall): array => [
                    (int) $activeCall->caller_id,
                    (int) $activeCall->recipient_id,
                ])->all(),
                ...$activeGroupParticipantIds,
            ]);

            if (in_array($callerId, $busyUserIds, true)) {
                $this->abortCall(409, 'you_are_busy', 'You are already in a call. End it before starting another.');
            }
            if (in_array($recipientId, $busyUserIds, true)) {
                $this->abortCall(409, 'user_busy', 'This person is already on a call.');
            }

            if (
                ! $this->hasClientAccess($caller)
                || ! $this->hasActiveLicense($caller)
                || ! $this->isOnline($caller)
                || ! $this->isOnline($recipient)
                || ! $this->canReceiveFrom($recipient, $caller)
            ) {
                $this->abortUnavailable();
            }

            $call = XConnectCallSession::query()->create([
                'call_id' => (string) Str::uuid(),
                'caller_id' => $caller->id,
                'recipient_id' => $recipient->id,
                'mode' => $mode,
                'status' => 'ringing',
                'expires_at' => now()->addSeconds(self::RingingCallTtlSeconds),
            ]);

            return ['call' => $call, 'caller' => $caller, 'recipient' => $recipient];
        });
        $call = $callContext['call'];
        $caller = $callContext['caller'];
        $recipient = $callContext['recipient'];

        try {
            $this->broadcastCallSignal($recipient, [
                'call_id' => $call->call_id,
                'type' => 'invite',
                'from' => $this->serializePerson($caller),
                'mode' => $call->mode,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            XConnectCallSession::query()
                ->whereKey($call->getKey())
                ->where('status', 'ringing')
                ->update(['status' => 'ended', 'expires_at' => now()]);

            return response()->json([
                'message' => 'The call invitation could not be delivered. The call was ended.',
                'code' => 'call_invite_delivery_failed',
            ], 503);
        }

        return response()->json([
            'data' => [
                'call_id' => $call->call_id,
                'recipient' => $this->serializePerson($recipient),
                'expires_at' => $call->expires_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function sendCallSignal(Request $request, string $callId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:offer,answer,ice-candidate,reject,hangup'],
            'payload' => ['sometimes', 'array'],
        ]);
        $type = $validated['type'];
        $payload = $this->normalizeCallSignalPayload($type, $validated['payload'] ?? []);

        if (strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > self::MaximumCallSignalBytes) {
            throw ValidationException::withMessages(['payload' => ['The call signal is too large.']]);
        }

        $this->validateCallSignalPayload($type, $payload);

        /** @var array{call: XConnectCallSession, caller: User, recipient: User, terminated: bool} $signalContext */
        $signalContext = DB::transaction(function () use ($callId, $type, $user): array {
            $call = XConnectCallSession::query()
                ->where('call_id', $callId)
                ->whereIn('status', ['ringing', 'active'])
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array((int) $user->id, [(int) $call->caller_id, (int) $call->recipient_id], true)) {
                abort(404, 'Call session is unavailable.');
            }

            $caller = User::query()->findOrFail($call->caller_id);
            $recipient = User::query()->findOrFail($call->recipient_id);

            if (
                ! $this->isOnline($caller)
                || ! $this->isOnline($recipient)
                || ! $this->canReceiveFrom($recipient, $caller)
            ) {
                $call->update(['status' => 'ended', 'expires_at' => now()]);

                return ['call' => $call, 'caller' => $caller, 'recipient' => $recipient, 'terminated' => true];
            }

            $senderId = (int) $user->id;
            $callIsRinging = $call->status === 'ringing';
            if (($type === 'offer' && ($senderId !== (int) $call->caller_id || ! $callIsRinging))
                || ($type === 'answer' && ($senderId !== (int) $call->recipient_id || ! $callIsRinging))
                || ($type === 'reject' && ($senderId !== (int) $call->recipient_id || ! $callIsRinging))
            ) {
                abort(403, 'This call signal is not allowed for this participant.');
            }

            if ($type === 'reject') {
                $call->update(['status' => 'rejected']);
            } elseif ($type === 'hangup') {
                $call->update(['status' => 'ended', 'expires_at' => now()]);
            } elseif ($type === 'answer') {
                $call->update(['status' => 'active', 'expires_at' => now()->addSeconds(self::PresenceTtlSeconds * 2)]);
            } elseif ($call->status === 'active') {
                $call->update(['expires_at' => now()->addSeconds(self::PresenceTtlSeconds * 2)]);
            }

            return ['call' => $call, 'caller' => $caller, 'recipient' => $recipient, 'terminated' => false];
        });

        $call = $signalContext['call'];
        $caller = $signalContext['caller'];
        $recipient = $signalContext['recipient'];
        if ($signalContext['terminated']) {
            try {
                $this->broadcastCallTermination($call, 'hangup');
            } catch (Throwable $exception) {
                report($exception);
            }

            $this->abortCall(404, 'not_reachable', 'This person is offline or cannot be reached on the current network.');
        }

        if ($type === 'ice-candidate' && ! $this->hasIceCandidate($payload)) {
            $this->logIgnoredIceCandidate($user, $call->call_id, $validated['payload'] ?? []);

            return response()->json(['data' => ['accepted' => true, 'ignored' => true]]);
        }

        $otherParticipant = (int) $user->id === (int) $call->caller_id ? $recipient : $caller;
        $this->broadcastCallSignal($otherParticipant, [
            'call_id' => $call->call_id,
            'type' => $type,
            'payload' => $payload,
            'from' => $this->serializePerson($user),
        ]);

        return response()->json(['data' => ['accepted' => true]]);
    }

    public function createGroupCall(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'recipient_ids' => ['required', 'array', 'min:2', 'max:7'],
            'recipient_ids.*' => ['required', 'string', 'max:160', 'distinct'],
            'mode' => ['required', 'string', 'in:audio,video'],
        ]);

        abort_unless(
            $this->hasClientAccess($user) && $this->hasActiveLicense($user) && $this->isOnline($user),
            403,
            'An active licensed workspace and online presence are required to start a call.'
        );

        $recipients = collect($validated['recipient_ids'])
            ->map(fn (string $identifier): User => $this->resolveReachableUser($identifier, $user))
            ->unique('id')
            ->values();
        if ($recipients->count() !== count($validated['recipient_ids'])) {
            throw ValidationException::withMessages(['recipient_ids' => ['Choose each participant only once.']]);
        }

        $participantIds = collect([$user->id])
            ->merge($recipients->pluck('id'))
            ->map(fn ($id): int => (int) $id)
            ->all();
        $context = DB::transaction(function () use ($user, $participantIds, $validated): array {
            $lockedUsers = User::query()
                ->whereIn('id', $participantIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $caller = $lockedUsers->get((int) $user->id);
            $recipients = $lockedUsers->except((int) $user->id)->values();

            if (! $caller instanceof User || $recipients->count() !== count($participantIds) - 1) {
                $this->abortUnavailable();
            }

            abort_unless(
                $this->hasClientAccess($caller) && $this->hasActiveLicense($caller) && $this->isOnline($caller),
                403,
                'An active licensed workspace and online presence are required to start a call.'
            );

            foreach ($recipients as $recipient) {
                if (! $this->isOnline($recipient) || ! $this->canReceiveFrom($recipient, $caller)) {
                    $this->abortUnavailable();
                }
            }

            $hasDirectCall = XConnectCallSession::query()
                ->whereIn('status', ['ringing', 'active'])
                ->where('expires_at', '>', now())
                ->where(fn (Builder $query) => $query->whereIn('caller_id', $participantIds)->orWhereIn('recipient_id', $participantIds))
                ->exists();
            $hasGroupCall = XConnectGroupCallParticipant::query()
                ->whereIn('user_id', $participantIds)
                ->whereIn('status', ['invited', 'joined'])
                ->whereHas('groupCall', fn (Builder $query) => $query->whereIn('status', ['ringing', 'active'])->where('expires_at', '>', now()))
                ->exists();
            abort_if($hasDirectCall || $hasGroupCall, 409, 'One of the selected people is already in a call.');

            $call = XConnectGroupCall::query()->create([
                'call_id' => (string) Str::uuid(),
                'creator_id' => $caller->id,
                'mode' => $validated['mode'],
                'status' => 'ringing',
                'expires_at' => now()->addSeconds(self::RingingCallTtlSeconds),
            ]);
            $call->participants()->create([
                'user_id' => $caller->id,
                'status' => 'joined',
                'joined_at' => now(),
            ]);

            foreach ($recipients as $recipient) {
                $call->participants()->create([
                    'user_id' => $recipient->id,
                    'status' => 'invited',
                ]);
            }

            return ['call' => $call, 'caller' => $caller, 'participants' => $recipients];
        });

        try {
            foreach ($context['participants'] as $recipient) {
                $this->broadcastCallSignal($recipient, [
                    'call_id' => $context['call']->call_id,
                    'type' => 'group-invite',
                    'mode' => $context['call']->mode,
                    'from' => $this->serializePerson($context['caller']),
                ]);
            }
        } catch (Throwable $exception) {
            try {
                DB::transaction(function () use ($context): void {
                    $call = XConnectGroupCall::query()
                        ->whereKey($context['call']->getKey())
                        ->lockForUpdate()
                        ->first();
                    if (! $call || ! in_array($call->status, ['ringing', 'active'], true)) {
                        return;
                    }

                    $call->forceFill(['status' => 'ended', 'expires_at' => now()])->save();
                    $call->participants()
                        ->where('status', 'invited')
                        ->update(['status' => 'declined', 'left_at' => now(), 'updated_at' => now()]);
                });
            } catch (Throwable $cleanupException) {
                Log::critical('X-Connect group call cleanup failed after invitation broadcast failure.', [
                    'call_id' => $context['call']->call_id,
                    'exception' => $cleanupException,
                ]);
            }

            Log::warning('X-Connect group call invitations could not be broadcast.', [
                'call_id' => $context['call']->call_id,
                'exception' => $exception,
            ]);

            abort(503, 'Could not notify group call participants. Please try again.');
        }

        return response()->json([
            'data' => [
                'call_id' => $context['call']->call_id,
                'mode' => $context['call']->mode,
                'participants' => $context['participants']->map(fn (User $participant): array => $this->serializePerson($participant))->values(),
                'expires_at' => $context['call']->expires_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function joinGroupCall(Request $request, string $callId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $call = XConnectGroupCall::query()
            ->where('call_id', $callId)
            ->whereIn('status', ['ringing', 'active'])
            ->where('expires_at', '>', now())
            ->firstOrFail();
        $participant = $call->participants()->where('user_id', $user->id)->where('status', 'invited')->firstOrFail();

        abort_unless($this->hasClientAccess($user) && $this->hasActiveLicense($user) && $this->isOnline($user), 404);
        $joined = $call->participants()
            ->where('status', 'joined')
            ->with('user')
            ->get()
            ->filter(fn (XConnectGroupCallParticipant $entry): bool => $entry->user instanceof User);
        foreach ($joined as $entry) {
            $peer = $entry->user;
            if (! $this->isOnline($peer) || ! $this->canReceiveFrom($peer, $user) || ! $this->canReceiveFrom($user, $peer)) {
                $this->abortUnavailable();
            }
        }

        DB::transaction(function () use ($participant, $call): void {
            $participant->forceFill([
                'status' => 'joined',
                'joined_at' => now(),
            ])->save();
            $call->forceFill([
                'status' => 'active',
                'expires_at' => now()->addSeconds(self::PresenceTtlSeconds * 2),
            ])->save();
        });

        $people = $joined->map(fn (XConnectGroupCallParticipant $entry): User => $entry->user)->values();
        foreach ($people as $peer) {
            $this->broadcastCallSignal($peer, [
                'call_id' => $call->call_id,
                'type' => 'group-join',
                'from' => $this->serializePerson($user),
            ]);
        }

        return response()->json([
            'data' => [
                'call_id' => $call->call_id,
                'mode' => $call->mode,
                'participants' => $people->map(fn (User $person): array => $this->serializePerson($person))->values(),
            ],
        ]);
    }

    public function leaveGroupCall(Request $request, string $callId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $call = XConnectGroupCall::query()
            ->where('call_id', $callId)
            ->whereIn('status', ['ringing', 'active'])
            ->where('expires_at', '>', now())
            ->firstOrFail();
        $participant = $call->participants()
            ->where('user_id', $user->id)
            ->whereIn('status', ['invited', 'joined'])
            ->firstOrFail();
        $wasJoined = $participant->status === 'joined';

        DB::transaction(function () use ($call, $participant, $wasJoined): void {
            $participant->forceFill([
                'status' => $wasJoined ? 'left' : 'declined',
                'left_at' => now(),
            ])->save();

            if (! $call->participants()->where('status', 'joined')->exists()) {
                $call->forceFill(['status' => 'ended', 'expires_at' => now()])->save();
            }
        });

        $remainingParticipants = $call->participants()
            ->whereIn('status', ['joined', 'invited'])
            ->with('user')
            ->get()
            ->filter(fn (XConnectGroupCallParticipant $entry): bool => $entry->user instanceof User);
        $callEnded = $call->fresh()->status === 'ended';
        foreach ($remainingParticipants as $entry) {
            $type = $callEnded ? 'group-ended' : ($wasJoined ? 'group-leave' : 'group-invite-cancelled');
            $this->broadcastCallSignal($entry->user, [
                'call_id' => $call->call_id,
                'type' => $type,
                'from' => $this->serializePerson($user),
            ]);
        }

        return response()->json(['data' => ['left' => true, 'ended' => $callEnded]]);
    }

    public function heartbeatGroupCall(Request $request, string $callId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $call = XConnectGroupCall::query()
            ->where('call_id', $callId)
            ->whereIn('status', ['ringing', 'active'])
            ->where('expires_at', '>', now())
            ->firstOrFail();
        $isJoined = $call->participants()
            ->where('user_id', $user->id)
            ->where('status', 'joined')
            ->exists();
        abort_unless($isJoined && $this->isOnline($user), 404);

        $call->forceFill(['expires_at' => now()->addSeconds(self::PresenceTtlSeconds * 2)])->save();

        return response()->json(['data' => ['expires_at' => $call->expires_at?->toIso8601String()]]);
    }

    public function sendGroupCallSignal(Request $request, string $callId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'target' => ['required', 'string', 'max:160'],
            'type' => ['required', 'string', 'in:offer,answer,ice-candidate'],
            'payload' => ['required', 'array'],
        ]);
        $type = $validated['type'];
        $payload = $this->normalizeCallSignalPayload($type, $validated['payload']);
        if (strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > self::MaximumCallSignalBytes) {
            throw ValidationException::withMessages(['payload' => ['The call signal is too large.']]);
        }
        $this->validateCallSignalPayload($type, $payload);

        $call = XConnectGroupCall::query()
            ->where('call_id', $callId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->firstOrFail();
        $senderIsMember = $call->participants()->where('user_id', $user->id)->where('status', 'joined')->exists();
        $target = $this->findUserByIdentifier($validated['target']);
        abort_unless($senderIsMember && $target && (int) $target->id !== (int) $user->id, 404);
        $targetIsMember = $call->participants()->where('user_id', $target->id)->where('status', 'joined')->exists();
        abort_unless($targetIsMember && $this->isOnline($user) && $this->isOnline($target), 404);
        abort_unless($this->canReceiveFrom($target, $user) && $this->canReceiveFrom($user, $target), 404);

        $call->forceFill(['expires_at' => now()->addSeconds(self::PresenceTtlSeconds * 2)])->save();
        if ($type === 'ice-candidate' && ! $this->hasIceCandidate($payload)) {
            $this->logIgnoredIceCandidate($user, $call->call_id, $validated['payload']);

            return response()->json(['data' => ['accepted' => true, 'ignored' => true]]);
        }

        $this->broadcastCallSignal($target, [
            'call_id' => $call->call_id,
            'type' => 'group-'.$type,
            'payload' => $payload,
            'from' => $this->serializePerson($user),
        ]);

        return response()->json(['data' => ['accepted' => true]]);
    }

    private function resolveReachableUser(string $identifier, User $caller): User
    {
        $target = $this->findUserByIdentifier($identifier);

        if (
            ! $target || (int) $target->id === (int) $caller->id
            || ! $this->isOnline($target)
            || ! $this->canReceiveFrom($target, $caller)
        ) {
            $this->abortUnavailable();
        }

        return $target;
    }

    private function resolvePublicRecipient(string $identifier, User $sender): User
    {
        $recipient = $this->findUserByIdentifier($identifier);

        if (
            ! $recipient
            || (int) $recipient->id === (int) $sender->id
            || $recipient->visibility !== 'public'
        ) {
            $this->abortUnavailable();
        }

        return $recipient;
    }

    private function resolveWorkspacePeer(string $identifier, User $user): User
    {
        $peer = $this->findUserByIdentifier($identifier);

        if (
            ! $peer || (int) $peer->id === (int) $user->id
            || ! $user->client_id
            || (int) $peer->client_id !== (int) $user->client_id
            || ! $this->hasClientAccess($peer, (int) $user->client_id)
        ) {
            $this->abortUnavailable();
        }

        $hasMessagingPermission = (int) $user->id === 1
            || $user->is_admin()
            || check_if(user_access((string) $user->id), 'staff_management');

        abort_unless($hasMessagingPermission, 403, 'Workspace messaging permission is required.');

        return $peer;
    }

    private function findUserByIdentifier(string $identifier): ?User
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $explicitUuid = str_starts_with($identifier, '@');
        $candidate = $explicitUuid ? substr($identifier, 1) : $identifier;
        $looksLikeUuid = preg_match('/^[0-9a-f]+$/i', $candidate) === 1
            && ($explicitUuid || preg_match('/[a-f]/i', $candidate) === 1);

        if ($looksLikeUuid) {
            $userId = get_id($candidate, 'user');
            if ($userId <= 0 || strtolower(make_uuid($userId, 'user')) !== strtolower($candidate)) {
                return null;
            }

            return User::query()->find($userId);
        }

        if ($explicitUuid) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $candidate) ?? '';
        if (strlen($digits) < 6 || strlen($digits) > 15) {
            return null;
        }

        $phoneColumn = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone_number, ' ', ''), '-', ''), '(', ''), ')', ''), '.', ''), '+', '')";
        $matches = User::query()
            ->whereNotNull('phone_verified_at')
            ->whereNotNull('phone_number')
            ->whereRaw($phoneColumn.' = ?', [$digits])
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function canReceiveFrom(
        User $recipient,
        User $caller,
        ?bool $recipientHasActiveLicense = null,
        ?bool $recipientHasClientAccess = null,
    ): bool {
        if (
            ! ($recipientHasClientAccess ?? $this->hasClientAccess($recipient))
            || ! ($recipientHasActiveLicense ?? $this->hasActiveLicense($recipient))
        ) {
            return false;
        }

        if ($this->networkMode($recipient) !== 'private') {
            return true;
        }

        return $recipient->client_id !== null
            && $caller->client_id !== null
            && (int) $recipient->client_id === (int) $caller->client_id;
    }

    private function isOnline(User $user): bool
    {
        return XConnectPresenceSession::query()
            ->where('user_id', $user->id)
            ->where('expires_at', '>', now())
            ->exists();
    }

    /**
     * @param  Collection<int, User>  $users
     * @return array{
     *     online_user_ids: list<int>,
     *     licensed_client_ids: list<int>,
     *     client_access_by_user: array<int, array<int, bool>>
     * }
     */
    private function reachabilityContext(Collection $users): array
    {
        $userIds = $users->pluck('id')->map(static fn ($id): int => (int) $id)->unique()->values();
        $clientIds = $users->pluck('client_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values();
        $onlineUserIds = XConnectPresenceSession::query()
            ->whereIn('user_id', $userIds)
            ->where('expires_at', '>', now())
            ->distinct()
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $licensedClientIds = License::query()
            ->whereIn('client_id', $clientIds)
            ->where('software_id', 1)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->distinct()
            ->pluck('client_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $clientAccessByUser = [];

        foreach (
            Client::query()
                ->whereIn('id', $clientIds)
                ->whereNull('deleted_at')
                ->get(['id', 'user_id']) as $client
        ) {
            $clientAccessByUser[(int) $client->user_id][(int) $client->id] = true;
        }

        foreach (
            UserClient::query()
                ->whereIn('user_id', $userIds)
                ->whereIn('client_id', $clientIds)
                ->whereNull('deleted_at')
                ->get(['user_id', 'client_id']) as $membership
        ) {
            $clientAccessByUser[(int) $membership->user_id][(int) $membership->client_id] = true;
        }

        return [
            'online_user_ids' => $onlineUserIds,
            'licensed_client_ids' => $licensedClientIds,
            'client_access_by_user' => $clientAccessByUser,
        ];
    }

    private function hasActiveLicense(User $user): bool
    {
        if (! $user->client_id) {
            return false;
        }

        return License::query()
            ->where('client_id', $user->client_id)
            ->where('software_id', 1)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    private function hasClientAccess(User $user, ?int $clientId = null): bool
    {
        $clientId ??= (int) $user->client_id;

        if ($clientId <= 0) {
            return false;
        }

        return Client::query()
            ->whereKey($clientId)
            ->whereNull('deleted_at')
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhereIn('clients.id', UserClient::query()
                        ->select('client_id')
                        ->where('user_id', $user->id)
                        ->whereNull('deleted_at'));
            })
            ->exists();
    }

    private function networkMode(User $user): string
    {
        return $user->xconnect_network_mode === 'private' ? 'private' : 'main';
    }

    private function hasVerifiedPhone(User $user): bool
    {
        return filled($user->phone_number) && $user->phone_verified_at !== null;
    }

    /**
     * @return array{id: string, uuid: string, name: string, phone_number: ?string, phone_dialing_available: bool}
     */
    private function serializePerson(User $user): array
    {
        $uuid = make_uuid((int) $user->id, 'user');

        return [
            'id' => $uuid,
            'uuid' => $uuid,
            'name' => (string) $user->name,
            'phone_number' => $this->hasVerifiedPhone($user) ? $user->phone_number : null,
            'phone_dialing_available' => $this->hasVerifiedPhone($user),
        ];
    }

    /**
     * @return array{id: string, uuid: string, name: string, username: string, profile_photo_url: string, bio: string}
     */
    private function serializePublicPerson(User $user): array
    {
        $uuid = make_uuid((int) $user->id, 'user');

        return [
            'id' => $uuid,
            'uuid' => $uuid,
            'name' => (string) $user->name,
            'username' => (string) $user->username,
            'profile_photo_url' => (string) $user->profile_photo_url,
            'bio' => Str::limit(strip_tags((string) $user->bio), 180),
        ];
    }

    /**
     * @return array{id: int, sender: array{id: string, uuid: string, name: string, phone_number: ?string, phone_dialing_available: bool}, text: string, content: string, status: string, created_at: ?string}
     */
    private function serializeWorkspaceMessage(Message $message): array
    {
        $sender = $message->sender;
        $senderData = $sender
            ? $this->serializePerson($sender)
            : ['id' => '', 'uuid' => '', 'name' => 'Former user', 'phone_number' => null, 'phone_dialing_available' => false];

        return [
            'id' => (int) $message->id,
            'sender' => $senderData,
            'text' => (string) $message->content,
            'content' => (string) $message->content,
            'status' => (string) $message->status,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: string, sender: array{id: string, uuid: string, name: string, phone_number: ?string, phone_dialing_available: bool}, recipient: array{id: string, uuid: string, name: string, phone_number: ?string, phone_dialing_available: bool}, text: string, content: string, status: string, created_at: ?string}
     */
    private function serializeDirectMessage(Message $message, int $viewerId): array
    {
        $sender = $message->sender;
        $recipient = $message->receiver;
        $formerUser = [
            'id' => '',
            'uuid' => '',
            'name' => 'Former user',
            'phone_number' => null,
            'phone_dialing_available' => false,
        ];
        $content = (string) $message->content;
        $attachments = $message->attachments
            ->map(function (ChatAttachment $attachment) use ($viewerId): ?array {
                $file = $attachment->file;
                if (! $file instanceof FileSystemItem || $file->trashed() || $file->type !== 'file') {
                    return null;
                }

                $isOwner = (int) $file->owner_id === $viewerId;
                $share = $isOwner
                    ? null
                    : $file->shares->first(
                        fn (FileShare $candidate): bool => (int) $candidate->user_id === $viewerId
                            && ! $candidate->isExpired()
                    );
                if (! $isOwner && ! $share instanceof FileShare) {
                    return null;
                }

                return [
                    'id' => make_uuid((int) $file->id, 'file_system_item'),
                    'name' => (string) $file->name,
                    'mime_type' => (string) ($file->mime_type ?: 'application/octet-stream'),
                    'size' => (int) $file->size,
                    'size_label' => $this->formatFileSize((int) $file->size),
                    'download_url' => $isOwner
                        ? 'api/v1/os/connect/files/'.make_uuid((int) $file->id, 'file_system_item').'/download'
                        : 'api/v1/os/connect/files/shared/'.$share->share_token.'/download',
                ];
            })
            ->filter()
            ->values()
            ->all();

        return [
            'id' => (string) $message->getKey(),
            'sender' => $sender instanceof User ? $this->serializePerson($sender) : $formerUser,
            'recipient' => $recipient instanceof User ? $this->serializePerson($recipient) : $formerUser,
            'text' => $content,
            'content' => $content,
            'attachments' => $attachments,
            'status' => (string) $message->status,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function decodeFileSystemItemId(string $encodedId): int
    {
        if (preg_match('/\A[0-9a-f]+\z/i', $encodedId) !== 1) {
            throw ValidationException::withMessages(['file_ids' => ['A selected file is invalid.']]);
        }

        $id = get_id($encodedId, 'file_system_item');
        if ($id < 1 || strtolower(make_uuid($id, 'file_system_item')) !== strtolower($encodedId)) {
            throw ValidationException::withMessages(['file_ids' => ['A selected file is invalid.']]);
        }

        return $id;
    }

    private function safeFileStoragePath(FileSystemItem $item): string
    {
        $path = (string) $item->storage_path;
        abort_unless(in_array($item->disk, ['local', 'public'], true) && $path !== '', 404);
        $disk = Storage::disk($item->disk);
        $diskRoot = realpath($disk->path(''));
        abort_unless($diskRoot !== false, 404);

        if (preg_match('/\Ahttps?:\/\//i', $path) === 1) {
            $diskUrl = rtrim((string) config("filesystems.disks.{$item->disk}.url"), '/');
            abort_unless(
                $item->disk === 'public' && $diskUrl !== '' && Str::startsWith($path, $diskUrl.'/'),
                404,
            );
            $path = rawurldecode(substr($path, strlen($diskUrl) + 1));
        }

        if (Str::startsWith($path, ['/', '\\']) || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1) {
            $absolutePath = realpath($path);
            abort_unless($diskRoot !== false && $absolutePath !== false, 404);
            $rootPrefix = rtrim($diskRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            abort_unless(str_starts_with($absolutePath, $rootPrefix), 404);
            $path = substr($absolutePath, strlen($rootPrefix));
        }

        $segments = explode('/', str_replace('\\', '/', $path));
        abort_if(in_array('..', $segments, true) || in_array('.', $segments, true), 404);
        $absolutePath = realpath($disk->path($path));
        $rootPrefix = rtrim($diskRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        abort_unless($absolutePath !== false && str_starts_with($absolutePath, $rootPrefix), 404);

        return substr($absolutePath, strlen($rootPrefix));
    }

    private function isDownloadableFile(FileSystemItem $file): bool
    {
        try {
            $path = $this->safeFileStoragePath($file);
        } catch (HttpExceptionInterface) {
            return false;
        }

        return Storage::disk($file->disk)->exists($path);
    }

    private function formatFileSize(int $size): string
    {
        if ($size < 1024) {
            return $size.' B';
        }

        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $size / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, $value >= 10 ? 0 : 1).' '.$unit;
            }
            $value /= 1024;
        }

        return $size.' B';
    }

    private function iceServers(User $user): array
    {
        $servers = [];
        $stunUrl = (string) config('services.xconnect.stun_server', '');
        if ($stunUrl !== '') {
            $servers[] = ['urls' => $stunUrl];
        }

        $turnUrls = config('services.xconnect.turn_urls', []);
        $sharedSecret = (string) config('services.xconnect.turn_shared_secret', '');
        if (is_array($turnUrls) && $turnUrls !== [] && $sharedSecret !== '') {
            $username = now()->addMinutes(10)->timestamp.':'.$user->id;
            $credential = base64_encode(hash_hmac('sha1', $username, $sharedSecret, true));
            $servers[] = [
                'urls' => $turnUrls,
                'username' => $username,
                'credential' => $credential,
            ];
        }

        return $servers;
    }

    /**
     * @param  array<string, mixed>  $signal
     */
    private function broadcastCallSignal(User $recipient, array $signal): void
    {
        event(new XConnectSignalReceived(
            make_uuid((int) $recipient->id, 'user'),
            $signal,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function validateCallSignalPayload(string $type, array $payload): void
    {
        if (in_array($type, ['offer', 'answer'], true)) {
            $description = $payload['sdp'] ?? null;
            $expectedType = $type;
            if (
                ! is_array($description)
                || ($description['type'] ?? null) !== $expectedType
                || ! is_string($description['sdp'] ?? null)
                || trim($description['sdp']) === ''
                || strlen($description['sdp']) > 7000
            ) {
                throw ValidationException::withMessages([
                    'payload' => ['The call description is invalid.'],
                ]);
            }
        }

        if ($type === 'ice-candidate') {
            $candidatePayload = $payload['candidate'] ?? null;
            $candidate = is_array($candidatePayload)
                ? ($candidatePayload['candidate'] ?? null)
                : $candidatePayload;

            if (! is_string($candidate) || strlen($candidate) > self::MaximumCallSignalBytes) {
                throw ValidationException::withMessages([
                    'payload' => ['The ICE candidate is invalid.'],
                ]);
            }
        }
    }

    /**
     * Normalize UUID CNAMEs for WebRTC SDP parser compatibility.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeCallSignalPayload(string $type, array $payload): array
    {
        if ($type === 'ice-candidate') {
            return [
                'candidate' => $this->extractIceCandidatePayload($payload) ?? ['candidate' => ''],
            ];
        }

        if (
            ! in_array($type, ['offer', 'answer'], true)
            || ! is_array($payload['sdp'] ?? null)
            || ! is_string($payload['sdp']['sdp'] ?? null)
        ) {
            return $payload;
        }

        $description = $payload['sdp'];
        $lines = preg_split('/\\r\\n|\\r|\\n/', $description['sdp']);

        if ($lines === false) {
            return $payload;
        }

        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        if ($lines !== []) {
            $lines = array_map(static function (string $line): string {
                return preg_replace_callback(
                    '/^([ \\t]*a=ssrc:\\d+[ \\t]+cname:)(\\{)?([0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})(\\})?([ \\t]*)$/i',
                    static function (array $matches): string {
                        if (($matches[2] !== '') !== ($matches[4] !== '')) {
                            return $matches[0];
                        }

                        return $matches[1].str_replace('-', '', $matches[3]).$matches[5];
                    },
                    $line,
                ) ?? $line;
            }, $lines);
            $description['sdp'] = implode("\r\n", $lines)."\r\n";
        }

        $payload['sdp'] = $description;

        return $payload;
    }

    /**
     * Extract a browser ICE candidate from common RTCIceCandidate and wrapped payload shapes.
     *
     * @return array{candidate: string, sdpMid?: string|null, sdpMLineIndex?: int|null, usernameFragment?: string|null}|null
     */
    private function extractIceCandidatePayload(mixed $value, int $depth = 0): ?array
    {
        if ($depth > 8) {
            return null;
        }

        if (is_string($value)) {
            return ['candidate' => $value];
        }

        if (! is_array($value)) {
            return null;
        }

        if (is_string($value['candidate'] ?? null)) {
            $candidate = ['candidate' => $value['candidate']];
            $this->copyIceCandidateMetadata($value, $candidate);

            return $candidate;
        }

        foreach (['candidate', 'iceCandidate', 'ice_candidate', 'candidateInit', 'candidate_init', 'payload', 'data'] as $key) {
            if (! array_key_exists($key, $value)) {
                continue;
            }

            $candidate = $this->extractIceCandidatePayload($value[$key], $depth + 1);
            if ($candidate === null) {
                continue;
            }

            $this->copyIceCandidateMetadata($value, $candidate);

            return $candidate;
        }

        return null;
    }

    /**
     * Copy only bounded, correctly typed RTCIceCandidate metadata.
     *
     * @param  array<string, mixed>  $source
     * @param  array{candidate: string, sdpMid?: string|null, sdpMLineIndex?: int|null, usernameFragment?: string|null}  $candidate
     */
    private function copyIceCandidateMetadata(array $source, array &$candidate): void
    {
        foreach (['sdpMid', 'sdpMLineIndex', 'usernameFragment'] as $field) {
            if (! array_key_exists($field, $source) || array_key_exists($field, $candidate)) {
                continue;
            }

            $value = $source[$field];
            $isValid = match ($field) {
                'sdpMLineIndex' => $value === null || (is_int($value) && $value >= 0),
                default => $value === null || (is_string($value) && strlen($value) <= 256),
            };

            if ($isValid) {
                $candidate[$field] = $value;
            }
        }
    }

    /**
     * Determine whether the normalized payload contains an ICE candidate worth forwarding.
     *
     * @param  array<string, mixed>  $payload
     */
    private function hasIceCandidate(array $payload): bool
    {
        $candidate = $payload['candidate']['candidate'] ?? null;

        return is_string($candidate) && trim($candidate) !== '';
    }

    /**
     * Log malformed candidate structure without recording candidate contents or IP addresses.
     *
     * @param  array<string, mixed>  $payload
     */
    private function logIgnoredIceCandidate(User $sender, string $callId, array $payload): void
    {
        Log::debug('Ignored an empty or unrecognized X-Connect ICE candidate.', [
            'call_id' => $callId,
            'sender_id' => $sender->id,
            'payload_keys' => array_keys($payload),
            'payload_value_types' => array_map(static fn (mixed $value): string => get_debug_type($value), $payload),
        ]);
    }

    private function refreshCallsForUser(User $user): void
    {
        $callIds = XConnectCallSession::query()
            ->whereIn('status', ['ringing', 'active'])
            ->where(function (Builder $query) use ($user): void {
                $query->where('caller_id', $user->id)
                    ->orWhere('recipient_id', $user->id);
            })
            ->pluck('id');

        foreach ($callIds as $callId) {
            $terminatedCall = DB::transaction(function () use ($callId, $user): ?XConnectCallSession {
                $call = XConnectCallSession::query()
                    ->whereKey($callId)
                    ->whereIn('status', ['ringing', 'active'])
                    ->lockForUpdate()
                    ->first();

                if (! $call) {
                    return null;
                }

                $caller = (int) $call->caller_id === (int) $user->id
                    ? $user
                    : User::query()->find($call->caller_id);
                $recipient = (int) $call->recipient_id === (int) $user->id
                    ? $user
                    : User::query()->find($call->recipient_id);

                if (
                    ! $caller || ! $recipient
                    || ! $call->expires_at
                    || $call->expires_at->isPast()
                    || ! $this->isOnline($caller)
                    || ! $this->isOnline($recipient)
                    || ! $this->canReceiveFrom($recipient, $caller)
                ) {
                    $call->update(['status' => 'ended', 'expires_at' => now()]);

                    return $call;
                }

                if ($call->status === 'active') {
                    $call->update(['expires_at' => now()->addSeconds(self::PresenceTtlSeconds * 2)]);
                }

                return null;
            });

            if ($terminatedCall) {
                $this->broadcastCallTermination($terminatedCall, 'hangup');
            }
        }
    }

    private function broadcastCallTermination(XConnectCallSession $call, string $type): void
    {
        $participants = [
            User::query()->find($call->caller_id),
            User::query()->find($call->recipient_id),
        ];

        foreach ($participants as $index => $participant) {
            $otherParticipant = $participants[1 - $index] ?? null;

            if ($participant && $otherParticipant && $this->isOnline($participant)) {
                $this->broadcastCallSignal($participant, [
                    'call_id' => $call->call_id,
                    'type' => $type,
                    'payload' => [],
                    'from' => $this->serializePerson($otherParticipant),
                ]);
            }
        }
    }

    private function abortUnavailable(): never
    {
        $this->abortCall(404, 'not_reachable', 'This person is offline or cannot be reached on the current network.');
    }

    private function abortCall(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'code' => $code,
        ], $status));
    }
}
