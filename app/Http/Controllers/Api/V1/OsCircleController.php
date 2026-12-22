<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserStatus;
use App\Events\XConnectCircleMessageReceived;
use App\Http\Controllers\Controller;
use App\Models\Circle;
use App\Models\CircleMembership;
use App\Models\KycApplication;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class OsCircleController extends Controller
{
    public function explore(Request $request): JsonResponse
    {
        $user = $request->user();
        $circles = Circle::query()
            ->where('status', 'active')
            ->where('visibility', 'public')
            ->where('join_policy', 'request')
            ->with('parent:id,name,slug')
            ->withCount('activeMemberships as members_count')
            ->orderBy('name')
            ->paginate(24);
        $membershipByCircleId = CircleMembership::query()
            ->where('user_id', $user->getKey())
            ->whereIn('circle_id', $circles->getCollection()->modelKeys())
            ->get(['circle_id', 'status', 'request_note', 'review_note', 'reviewed_at'])
            ->keyBy('circle_id');
        $preKycApproved = $this->userHasCommunityPreApproval($user);

        return response()->json([
            'data' => [
                'circles' => $circles->getCollection()->map(function (Circle $circle) use ($membershipByCircleId, $preKycApproved): array {
                    $serialized = $this->serializeCircle($circle);
                    $membership = $membershipByCircleId->get($circle->getKey());
                    $serialized['membership_status'] = $membership?->status;
                    $serialized['request_note'] = $membership?->request_note;
                    $serialized['review_note'] = $membership?->review_note;
                    $serialized['reviewed_at'] = $membership?->reviewed_at?->toIso8601String();
                    $serialized['can_request'] = $preKycApproved
                        && ! in_array($serialized['membership_status'], [
                            CircleMembership::Requested,
                            CircleMembership::Active,
                            CircleMembership::Invited,
                            'suspended',
                        ], true);

                    return $serialized;
                })->values(),
                'pre_kyc_approved' => $preKycApproved,
                'pagination' => [
                    'current_page' => $circles->currentPage(),
                    'last_page' => $circles->lastPage(),
                    'total' => $circles->total(),
                ],
            ],
        ]);
    }

    public function requestToJoin(Request $request, Circle $circle): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->userHasCommunityPreApproval($user), 403, 'Your community pre-KYC must be approved before requesting to join a circle.');
        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        [$membership, $message, $statusCode] = DB::transaction(function () use ($circle, $user, $validated): array {
            $lockedCircle = Circle::query()->lockForUpdate()->findOrFail($circle->getKey());
            abort_unless($lockedCircle->status === 'active' && $lockedCircle->visibility === 'public' && $lockedCircle->join_policy === 'request', 404, 'This circle is not open for join requests.');

            $membership = CircleMembership::query()
                ->where('circle_id', $lockedCircle->getKey())
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first() ?? new CircleMembership([
                    'circle_id' => $lockedCircle->getKey(),
                    'user_id' => $user->getKey(),
                ]);

            if (in_array($membership->status, [CircleMembership::Requested, CircleMembership::Active, CircleMembership::Invited], true)) {
                return [
                    $membership,
                    $membership->status === CircleMembership::Active
                        ? 'You are already a member of this circle.'
                        : ($membership->status === CircleMembership::Invited
                            ? 'Your request was accepted. Complete identity review before circle chat is enabled.'
                            : 'Your request is already awaiting review.'),
                    200,
                ];
            }
            abort_if($membership->status === 'suspended', 403, 'Your membership in this circle is suspended. Contact a Core X administrator.');

            $membership->fill([
                'invited_by_id' => null,
                'role' => CircleMembership::Member,
                'status' => CircleMembership::Requested,
                'request_note' => filled($validated['message'] ?? null) ? trim($validated['message']) : null,
                'review_note' => null,
                'reviewed_by_id' => null,
                'reviewed_at' => null,
                'joined_at' => null,
            ])->save();

            return [$membership, 'Your circle request was sent for review.', 202];
        });

        return response()->json([
            'message' => $message,
            'data' => [
                'membership_status' => $membership->status,
                'request_note' => $membership->request_note,
                'review_note' => $membership->review_note,
            ],
        ], $statusCode);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $memberships = CircleMembership::query()
            ->where('user_id', $user->id)
            ->where('status', CircleMembership::Active)
            ->where(function (Builder $query) use ($user): void {
                if (in_array((int) $user->getKey(), [1, 2], true)) {
                    return;
                }

                $query->whereHas('user.kycApplications', fn (Builder $kycQuery) => $kycQuery->where('status', KycApplication::Approved));
            })
            ->whereHas('circle', fn (Builder $query) => $query->where('status', 'active'))
            ->with(['circle' => fn (Relation $query) => $query->with('parent:id,name,slug')->withCount('activeMemberships as members_count')])
            ->orderBy('circle_id')
            ->get();

        return response()->json([
            'data' => [
                'circles' => $memberships->map(fn (CircleMembership $membership): array => [
                    ...$this->serializeCircle($membership->circle),
                    'membership' => [
                        'role' => $membership->role,
                        'joined_at' => $membership->joined_at?->toIso8601String(),
                    ],
                ])->values(),
            ],
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $circles = Circle::query()
            ->with('parent:id,name,slug')
            ->with(['memberships' => fn (Relation $query) => $query->where('status', CircleMembership::Active)->where('role', CircleMembership::Lead)->with('user:id,name,email,phone_number,visibility')])
            ->withCount('activeMemberships as members_count')
            ->orderBy('parent_id')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => ['circles' => $circles->map(fn (Circle $circle): array => $this->serializeCircle($circle, true, $request->user()))->values()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:circles,id'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'focus' => ['nullable', 'string', 'max:120'],
            'summary' => ['nullable', 'string', 'max:2000'],
            'visibility' => ['required', Rule::in(['private', 'public'])],
            'join_policy' => ['required', Rule::in(['invite_only', 'request'])],
        ]);
        abort_if($validated['join_policy'] === 'request' && $validated['visibility'] !== 'public', 422, 'Only public circles can accept join requests.');

        $name = trim($validated['name']);
        $baseSlug = Str::slug($name) ?: 'circle';
        $slug = $baseSlug;
        $suffix = 2;
        while (Circle::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        $circle = DB::transaction(function () use ($request, $validated, $name, $slug): Circle {
            $circle = Circle::query()->create([
                'parent_id' => $validated['parent_id'] ?? null,
                'created_by_id' => $request->user()->id,
                'name' => $name,
                'slug' => $slug,
                'focus' => filled($validated['focus'] ?? null) ? trim($validated['focus']) : null,
                'summary' => filled($validated['summary'] ?? null) ? trim($validated['summary']) : null,
                'status' => 'active',
                'visibility' => $validated['visibility'],
                'join_policy' => $validated['join_policy'],
            ]);

            $circle->memberships()->create([
                'user_id' => $request->user()->getKey(),
                'invited_by_id' => $request->user()->getKey(),
                'role' => CircleMembership::Lead,
                'status' => CircleMembership::Active,
                'joined_at' => now(),
            ]);

            return $circle;
        });

        return response()->json([
            'message' => 'Co Dev circle created.',
            'data' => ['circle' => $this->serializeCircle($circle->load('parent'))],
        ], 201);
    }

    public function update(Request $request, Circle $circle): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:circles,id'],
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'focus' => ['sometimes', 'nullable', 'string', 'max:120'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(['active', 'paused', 'archived'])],
            'visibility' => ['sometimes', Rule::in(['private', 'public'])],
            'join_policy' => ['sometimes', Rule::in(['invite_only', 'request'])],
        ]);
        $visibility = $validated['visibility'] ?? $circle->visibility;
        $joinPolicy = $validated['join_policy'] ?? $circle->join_policy;
        abort_if($joinPolicy === 'request' && $visibility !== 'public', 422, 'Only public circles can accept join requests.');

        if (array_key_exists('parent_id', $validated) && $validated['parent_id'] !== null) {
            abort_if((int) $validated['parent_id'] === (int) $circle->getKey(), 422, 'A circle cannot be its own parent.');
            $parent = Circle::query()->findOrFail($validated['parent_id']);
            while ($parent) {
                abort_if((int) $parent->getKey() === (int) $circle->getKey(), 422, 'A circle cannot be placed under one of its own subsets.');
                $parent = $parent->parent;
            }
        }

        $circle->fill($validated);
        if (array_key_exists('name', $validated)) {
            $circle->name = trim($validated['name']);
        }
        foreach (['focus', 'summary'] as $field) {
            if (array_key_exists($field, $validated) && is_string($validated[$field])) {
                $circle->{$field} = trim($validated[$field]);
            }
        }
        $circle->save();

        return response()->json([
            'message' => 'Circle settings saved.',
            'data' => ['circle' => $this->serializeCircle($circle->load('parent'), true)],
        ]);
    }

    public function members(Request $request, Circle $circle): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $memberships = $circle->memberships()
            ->with('user:id,name,email,phone_number,visibility')
            ->orderByRaw("CASE status WHEN 'requested' THEN 0 WHEN 'active' THEN 1 WHEN 'invited' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE role WHEN 'lead' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        return response()->json([
            'data' => ['members' => $memberships->map(fn (CircleMembership $membership): array => $this->serializeMembership($membership, $request->user()))->values()],
        ]);
    }

    public function addMember(Request $request, Circle $circle): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate(['user_identifier' => ['required', 'string', 'max:160']]);
        $user = $this->resolveUser($validated['user_identifier']);
        abort_unless($this->userHasApprovedKyc($user), 422, 'Approve the member’s Co Dev KYC application before adding them to a circle.');
        $membership = CircleMembership::query()->firstOrNew([
            'circle_id' => $circle->getKey(),
            'user_id' => $user->getKey(),
        ]);
        $membership->fill([
            'invited_by_id' => $request->user()->getKey(),
            'role' => CircleMembership::Member,
            'status' => CircleMembership::Active,
            'review_note' => null,
            'reviewed_by_id' => $request->user()->getKey(),
            'reviewed_at' => now(),
            'joined_at' => now(),
        ]);
        $membership->save();

        return response()->json([
            'message' => 'Member added to the circle.',
            'data' => ['membership' => $this->serializeMembership($membership->load('user:id,name,email,phone_number,visibility'), $request->user())],
        ], 201);
    }

    public function updateMember(Request $request, Circle $circle, CircleMembership $membership): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        abort_unless((int) $membership->circle_id === (int) $circle->getKey(), 404);
        $validated = $request->validate([
            'role' => ['sometimes', Rule::in([CircleMembership::Member, CircleMembership::Lead])],
            'status' => ['sometimes', Rule::in([CircleMembership::Requested, CircleMembership::Active, CircleMembership::Invited, CircleMembership::Denied, 'suspended', 'left'])],
            'review_note' => ['nullable', 'string', 'max:1000', 'required_if:status,'.CircleMembership::Denied.',suspended'],
        ]);
        if (($validated['status'] ?? null) === CircleMembership::Active) {
            abort_unless($this->userHasApprovedKyc($membership->user()->firstOrFail()), 422, 'Approve the member’s Co Dev KYC application before reactivating them.');
        }

        DB::transaction(function () use ($request, $circle, $membership, $validated): void {
            $lockedCircle = Circle::query()->lockForUpdate()->findOrFail($circle->getKey());
            $lockedMembership = CircleMembership::query()->lockForUpdate()->findOrFail($membership->getKey());
            abort_unless((int) $lockedMembership->circle_id === (int) $lockedCircle->getKey(), 404);

            if (($validated['role'] ?? null) === CircleMembership::Lead) {
                abort_unless(($validated['status'] ?? $lockedMembership->status) === CircleMembership::Active, 422, 'Only an active circle member can be a circle lead.');
                CircleMembership::query()
                    ->where('circle_id', $lockedCircle->getKey())
                    ->where('status', CircleMembership::Active)
                    ->where('role', CircleMembership::Lead)
                    ->where('id', '<>', $lockedMembership->getKey())
                    ->update(['role' => CircleMembership::Member, 'updated_at' => now()]);
            }

            $lockedMembership->fill($validated);
            if (array_key_exists('status', $validated)) {
                if ($validated['status'] === CircleMembership::Requested) {
                    $lockedMembership->reviewed_by_id = null;
                    $lockedMembership->reviewed_at = null;
                } else {
                    $lockedMembership->reviewed_by_id = $request->user()->getKey();
                    $lockedMembership->reviewed_at = now();
                }

                if (! in_array($validated['status'], [CircleMembership::Denied, 'suspended'], true)) {
                    $lockedMembership->review_note = null;
                }
            }
            if (($validated['status'] ?? null) === CircleMembership::Active && $lockedMembership->joined_at === null) {
                $lockedMembership->joined_at = now();
            }
            if (($validated['status'] ?? null) !== CircleMembership::Active && $lockedMembership->role === CircleMembership::Lead) {
                $lockedMembership->role = CircleMembership::Member;
            }
            $lockedMembership->save();
        });
        $updatedMembership = $membership->fresh()->load('user:id,name,email,phone_number,visibility');

        return response()->json([
            'message' => 'Circle membership updated.',
            'data' => ['membership' => $this->serializeMembership($updatedMembership, $request->user())],
        ]);
    }

    public function removeMember(Request $request, Circle $circle, CircleMembership $membership): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        abort_unless((int) $membership->circle_id === (int) $circle->getKey(), 404);
        DB::transaction(function () use ($request, $circle, $membership): void {
            Circle::query()->lockForUpdate()->findOrFail($circle->getKey());
            $lockedMembership = CircleMembership::query()->lockForUpdate()->findOrFail($membership->getKey());
            $lockedMembership->forceFill([
                'status' => 'left',
                'role' => CircleMembership::Member,
                'review_note' => null,
                'reviewed_by_id' => $request->user()->getKey(),
                'reviewed_at' => now(),
            ])->save();
        });

        return response()->json(['message' => 'Member removed from the circle.']);
    }

    public function messages(Request $request, Circle $circle): JsonResponse
    {
        $user = $request->user();
        $this->authorizeMembership($circle, $user);
        $messages = Message::query()
            ->where('circle_id', $circle->getKey())
            ->whereNull('deleted_at')
            ->with('sender:id,name,visibility')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (Message $message): array => $this->serializeMessage($message, $user));

        return response()->json([
            'data' => ['circle' => $this->serializeCircle($circle), 'messages' => $messages],
        ]);
    }

    public function sendMessage(Request $request, Circle $circle): JsonResponse
    {
        $user = $request->user();
        $this->authorizeMembership($circle, $user);
        $validated = $request->validate(['text' => ['required', 'string', 'max:2000']]);
        $text = trim($validated['text']);
        if ($text === '') {
            throw ValidationException::withMessages(['text' => ['Write a message before sending.']]);
        }

        $message = Message::query()->create([
            'circle_id' => $circle->getKey(),
            'client_id' => null,
            'sender_id' => $user->getKey(),
            'reciever_id' => null,
            'status' => 'unread',
            'level' => 'info',
            'content' => $text,
        ])->load('sender:id,name,visibility');
        $serialized = $this->serializeMessage($message, $user);

        try {
            $approvedUserIds = KycApplication::query()
                ->where('status', KycApplication::Approved)
                ->select('user_id');
            $recipientUserIds = $circle->activeMemberships()
                ->where(function (Builder $query) use ($approvedUserIds): void {
                    $query->whereIn('user_id', [1, 2])
                        ->orWhereIn('user_id', $approvedUserIds);
                })
                ->pluck('user_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $circleUuid = make_uuid((int) $circle->getKey());
            $recipients = User::query()->whereKey($recipientUserIds)->get(['id']);
            foreach ($recipients as $recipient) {
                event(new XConnectCircleMessageReceived(
                    $circleUuid,
                    make_uuid((int) $recipient->getKey(), 'user'),
                    $this->serializeMessage($message, $recipient),
                ));
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return response()->json(['data' => ['message' => $serialized]], 201);
    }

    private function authorizeCoreXAdmin(Request $request): void
    {
        abort_unless(in_array((int) $request->user()?->getAuthIdentifier(), [1, 2], true), 403, 'Circle management is restricted to the Core X administrators.');
    }

    private function authorizeMembership(Circle $circle, User $user): void
    {
        abort_unless($circle->status === 'active', 404);
        abort_unless($this->userHasApprovedKyc($user), 403, 'Your Co Dev identity review must be approved before using circle chat.');
        abort_unless($circle->memberships()
            ->where('user_id', $user->getKey())
            ->where('status', CircleMembership::Active)
            ->exists(), 403, 'You are not an active member of this circle.');
    }

    private function userHasApprovedKyc(User $user): bool
    {
        return in_array((int) $user->getKey(), [1, 2], true)
            || $user->kycApplications()->where('status', KycApplication::Approved)->exists();
    }

    private function userHasCommunityPreApproval(User $user): bool
    {
        return in_array((int) $user->getKey(), [1, 2], true)
            || ($user->status?->value === UserStatus::ACTIVE->value
                && filled($user->email_verified_at)
                && filled($user->phone_number)
                && data_get($user->meta, 'co_dev_pre_kyc.status') === 'approved');
    }

    private function resolveUser(string $identifier): User
    {
        $identifier = trim(ltrim($identifier, '@'));
        $userId = ctype_digit($identifier) ? (int) $identifier : get_id($identifier, 'user');
        abort_if($userId < 1, 404, 'The Core X account could not be found.');

        return User::query()->findOrFail($userId);
    }

    /** @return array<string, mixed> */
    private function serializeCircle(Circle $circle, bool $includeAdminFields = false, ?User $viewer = null): array
    {
        $serialized = [
            'id' => $circle->getKey(),
            'uuid' => make_uuid((int) $circle->getKey()),
            'parent_id' => $circle->parent_id,
            'name' => $circle->name,
            'slug' => $circle->slug,
            'focus' => $circle->focus,
            'summary' => $circle->summary,
            'status' => $circle->status,
            'visibility' => $circle->visibility,
            'join_policy' => $circle->join_policy,
            'members_count' => (int) ($circle->members_count ?? $circle->activeMemberships()->count()),
            'parent' => $circle->parent ? ['id' => $circle->parent->getKey(), 'name' => $circle->parent->name, 'slug' => $circle->parent->slug] : null,
        ];

        if ($includeAdminFields) {
            $serialized['created_by_id'] = $circle->created_by_id;
            $serialized['leaders'] = $circle->relationLoaded('memberships')
                ? $circle->memberships->map(fn (CircleMembership $membership): array => $this->serializeMembership($membership, $viewer))->values()
                : [];
        }

        return $serialized;
    }

    /** @return array<string, mixed> */
    private function serializeMembership(CircleMembership $membership, ?User $viewer = null): array
    {
        $user = $membership->user;
        $isPublic = $user?->visibility === 'public';
        $identityVisibleToMembers = in_array($user?->visibility, ['public', 'protected'], true);
        $canViewPrivateName = in_array((int) $viewer?->getKey(), [1, 2], true);

        return [
            'id' => $membership->getKey(),
            'role' => $membership->role,
            'status' => $membership->status,
            'request_note' => $membership->request_note,
            'review_note' => $membership->review_note,
            'reviewed_at' => $membership->reviewed_at?->toIso8601String(),
            'joined_at' => $membership->joined_at?->toIso8601String(),
            'user' => $user ? [
                'id' => $identityVisibleToMembers ? make_uuid((int) $user->getKey(), 'user') : null,
                'name' => $identityVisibleToMembers || $canViewPrivateName ? $user->name : 'Private member',
                'email' => $isPublic ? $user->email : null,
                'phone_number' => $isPublic ? $user->phone_number : null,
                'visibility' => $user->visibility,
            ] : null,
        ];
    }

    /** @return array{id: string, text: string, sender: array{id: string, uuid: string, name: string}, created_at: string|null} */
    private function serializeMessage(Message $message, User $viewer): array
    {
        $sender = $message->sender;
        $isPublic = $sender?->visibility === 'public';
        $identityVisibleToMembers = in_array($sender?->visibility, ['public', 'protected'], true);
        $senderId = $sender && $identityVisibleToMembers ? make_uuid((int) $sender->getKey(), 'user') : null;
        $canViewPrivateName = $sender && (int) $sender->getKey() === (int) $viewer->getKey()
            || in_array((int) $viewer->getKey(), [1, 2], true);

        return [
            'id' => (string) $message->getKey(),
            'text' => (string) $message->content,
            'is_mine' => $sender && (int) $sender->getKey() === (int) $viewer->getKey(),
            'sender' => [
                'id' => $senderId,
                'uuid' => $senderId,
                'name' => $sender && ($identityVisibleToMembers || $canViewPrivateName) ? $sender->name : 'Private member',
            ],
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }
}
