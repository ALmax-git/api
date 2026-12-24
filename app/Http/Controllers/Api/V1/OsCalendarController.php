<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use App\Models\Event;
use App\Models\Todo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;

class OsCalendarController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $user = $this->currentUser($request);
        $from = CarbonImmutable::parse($filters['from'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $to = CarbonImmutable::parse($filters['to'] ?? now()->endOfMonth()->toDateString())->endOfDay();
        $clientId = $user->client_id ? (int) $user->client_id : null;

        $calendarEvents = CalendarEvent::query()
            ->whereNull('deleted_at')
            ->where(function (Builder $query) use ($user, $clientId): void {
                $query->where('user_id', $user->id);
                if ($clientId) {
                    $query->orWhere(function (Builder $workspaceEvents) use ($clientId): void {
                        $workspaceEvents->where('client_id', $clientId)
                            ->where('visibility', '!=', 'private');
                    });
                }
            })
            ->where(function (Builder $query) use ($from, $to): void {
                $query->where('start', '<=', $to)
                    ->where(function (Builder $overlapping) use ($from): void {
                        $overlapping->whereNull('end')
                            ->orWhere('end', '>=', $from);
                    });
            })
            ->orderBy('start')
            ->orderBy('id')
            ->limit(300)
            ->get();

        $tasks = Todo::query()
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere('staff_id', $user->id);
            })
            ->where(function (Builder $query) use ($clientId): void {
                if ($clientId) {
                    $query->whereNull('client_id')->orWhere('client_id', $clientId);
                } else {
                    $query->whereNull('client_id');
                }
            })
            ->whereBetween('due_date', [$from, $to])
            ->orderBy('due_date')
            ->orderBy('id')
            ->limit(300)
            ->get();

        $businessEvents = $clientId
            ? Event::query()
                ->where('client_id', $clientId)
                ->whereIn('status', ['published', 'scheduled'])
                ->where(function (Builder $query) use ($from, $to): void {
                    $query->whereBetween('start_time', [$from, $to])
                        ->orWhereBetween('starting_day', [$from, $to])
                        ->orWhere(function (Builder $overlapping) use ($from, $to): void {
                            $overlapping->whereNotNull('start_time')
                                ->whereNotNull('end_time')
                                ->where('start_time', '<=', $to)
                                ->where('end_time', '>=', $from);
                        })
                        ->orWhere(function (Builder $overlapping) use ($from, $to): void {
                            $overlapping->whereNotNull('starting_day')
                                ->whereNotNull('closing_day')
                                ->where('starting_day', '<=', $to)
                                ->where('closing_day', '>=', $from);
                        });
                })
                ->orderByRaw('COALESCE(start_time, starting_day)')
                ->orderBy('id')
                ->limit(300)
                ->get()
            : collect();

        return response()->json([
            'success' => true,
            'data' => [
                'calendar_events' => $calendarEvents
                    ->map(fn (CalendarEvent $event): array => $this->serializeCalendarEvent($event, $user))
                    ->values(),
                'tasks' => $tasks->map(fn (Todo $task): array => [
                    'id' => make_uuid((int) $task->id, 'task'),
                    'title' => $task->title,
                    'status' => $task->status,
                    'priority' => $task->priority,
                    'due_date' => $task->due_date?->toIso8601String(),
                    'source' => 'task',
                ])->values(),
                'business_events' => $businessEvents
                    ->map(fn (Event $event): array => $this->serializeBusinessEvent($event))
                    ->values(),
            ],
        ]);
    }

    public function storeEvent(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $data = $request->validate($this->eventRules());
        $scope = $data['scope'] ?? 'personal';
        if ($scope === 'workspace' && ! $user->client_id) {
            throw ValidationException::withMessages([
                'scope' => 'Select an active workspace before creating a shared event.',
            ]);
        }

        $clientId = $scope === 'workspace' ? (int) $user->client_id : null;

        $event = CalendarEvent::query()->create([
            'user_id' => $user->id,
            'client_id' => $clientId,
            'title' => trim($data['title']),
            'url' => $data['url'] ?? null,
            'start' => $data['start'],
            'end' => $data['end'] ?? null,
            'status' => $data['status'] ?? 'pending',
            'type' => $data['type'] ?? 'event',
            'visibility' => $data['visibility'] ?? ($scope === 'workspace' ? 'internal' : 'private'),
            'background' => $data['background'] ?? '#64748b',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->serializeCalendarEvent($event, $user),
        ], 201);
    }

    public function updateEvent(Request $request, string $calendarEvent): JsonResponse
    {
        $user = $this->currentUser($request);
        $event = $this->ownedCalendarEvent($user, $calendarEvent);
        if (! $request->has('start') && $request->has('end')) {
            $request->merge(['start' => $event->start?->toIso8601String()]);
        }
        $data = $request->validate($this->eventRules(partial: true));

        if (array_key_exists('title', $data)) {
            $data['title'] = trim($data['title']);
        }

        unset($data['scope']);
        $event->fill($data);
        if ($event->end !== null && $event->end->lt($event->start)) {
            throw ValidationException::withMessages([
                'end' => 'The end time must be after the start time.',
            ]);
        }

        $event->save();

        return response()->json([
            'success' => true,
            'data' => $this->serializeCalendarEvent($event->refresh(), $user),
        ]);
    }

    public function destroyEvent(Request $request, string $calendarEvent): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ownedCalendarEvent($user, $calendarEvent)->delete();

        return response()->json(['success' => true]);
    }

    private function currentUser(Request $request): User
    {
        abort_unless($request->user() instanceof User, 401, 'Sign in to continue.');

        return $request->user();
    }

    /** @return array<string, array<int, string|In>> */
    private function eventRules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'title' => [$required, 'string', 'max:255'],
            'start' => [$required, 'date'],
            'end' => ['sometimes', 'nullable', 'date', 'after_or_equal:start'],
            'url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'status' => ['sometimes', Rule::in(['pending', 'completed'])],
            'type' => ['sometimes', Rule::in(['meeting', 'reminder', 'event', 'task'])],
            'visibility' => ['sometimes', Rule::in(['public', 'private', 'internal'])],
            'background' => ['sometimes', 'nullable', 'regex:/\A#[a-fA-F0-9]{6}\z/'],
            'scope' => ['sometimes', Rule::in(['personal', 'workspace'])],
        ];
    }

    private function ownedCalendarEvent(User $user, string $identifier): CalendarEvent
    {
        return CalendarEvent::query()
            ->whereNull('deleted_at')
            ->whereKey($this->resolveId($identifier))
            ->where('user_id', $user->id)
            ->where(function (Builder $query) use ($user): void {
                if ($user->client_id) {
                    $query->whereNull('client_id')->orWhere('client_id', $user->client_id);
                } else {
                    $query->whereNull('client_id');
                }
            })
            ->firstOrFail();
    }

    private function resolveId(string $identifier): ?int
    {
        if (ctype_digit($identifier)) {
            return (int) $identifier;
        }

        $id = get_id(ltrim($identifier, '#'), 'any');

        return $id > 0 ? $id : null;
    }

    /** @return array<string, mixed> */
    private function serializeCalendarEvent(CalendarEvent $event, User $user): array
    {
        return [
            'id' => make_uuid((int) $event->id),
            'title' => $event->title,
            'url' => $event->url,
            'start' => $event->start?->toIso8601String(),
            'end' => $event->end?->toIso8601String(),
            'status' => $event->status,
            'type' => $event->type,
            'visibility' => $event->visibility,
            'background' => $event->background,
            'source' => 'calendar_event',
            'can_edit' => (int) $event->user_id === (int) $user->id,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeBusinessEvent(Event $event): array
    {
        $start = $event->start_time ?? $event->starting_day;
        $end = $event->end_time ?? $event->closing_day;

        return [
            'id' => make_uuid((int) $event->id),
            'title' => $event->title,
            'description' => $event->description,
            'location' => $event->location,
            'start' => $start?->toIso8601String(),
            'end' => $end?->toIso8601String(),
            'status' => $event->status?->value ?? 'scheduled',
            'type' => 'business_event',
            'url' => $event->external_url,
            'price' => (float) $event->price,
            'source' => 'event',
            'can_edit' => false,
        ];
    }
}
