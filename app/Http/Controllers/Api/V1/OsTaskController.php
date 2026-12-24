<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OsTaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['pending', 'in_progress', 'completed'])],
            'scope' => ['nullable', Rule::in(['all', 'personal', 'workspace'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $this->currentUser($request);
        $query = $this->visibleTasks($user);

        if (filled($filters['search'] ?? null)) {
            $search = trim($filters['search']);
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        if (($filters['scope'] ?? 'all') === 'personal') {
            $query->whereNull('client_id');
        } elseif (($filters['scope'] ?? 'all') === 'workspace') {
            $query->where('client_id', $user->client_id);
        }

        $tasks = $query
            ->orderByRaw("CASE WHEN status = 'completed' THEN 1 ELSE 0 END")
            ->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json([
            'success' => true,
            'data' => $tasks->getCollection()->map(fn (Todo $task): array => $this->serializeTask($task, $user))->values(),
            'pagination' => [
                'current_page' => $tasks->currentPage(),
                'last_page' => $tasks->lastPage(),
                'has_more' => $tasks->hasMorePages(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'status' => ['sometimes', Rule::in(['pending', 'in_progress', 'completed'])],
            'priority' => ['sometimes', Rule::in(['low', 'medium', 'high'])],
            'due_date' => ['nullable', 'date'],
            'scope' => ['sometimes', Rule::in(['personal', 'workspace'])],
        ]);
        if (($data['scope'] ?? 'personal') === 'workspace' && ! $user->client_id) {
            throw ValidationException::withMessages([
                'scope' => 'Select an active workspace before creating a workspace task.',
            ]);
        }

        $clientId = ($data['scope'] ?? 'personal') === 'workspace'
            ? (int) $user->client_id
            : null;

        $task = Todo::query()->create([
            'user_id' => $user->id,
            'staff_id' => null,
            'client_id' => $clientId,
            'title' => trim($data['title']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'status' => $data['status'] ?? 'pending',
            'priority' => $data['priority'] ?? 'medium',
            'due_date' => $data['due_date'] ?? null,
            'has_attachment' => false,
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->serializeTask($task, $user),
        ], 201);
    }

    public function update(Request $request, string $task): JsonResponse
    {
        $user = $this->currentUser($request);
        $todo = $this->ownedTask($user, $task);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'status' => ['sometimes', Rule::in(['pending', 'in_progress', 'completed'])],
            'priority' => ['sometimes', Rule::in(['low', 'medium', 'high'])],
            'due_date' => ['sometimes', 'nullable', 'date'],
        ]);

        if (array_key_exists('title', $data)) {
            $data['title'] = trim($data['title']);
        }

        if (array_key_exists('description', $data)) {
            $data['description'] = trim((string) $data['description']) ?: null;
        }

        $todo->fill($data);
        $todo->save();

        return response()->json([
            'success' => true,
            'data' => $this->serializeTask($todo->refresh(), $user),
        ]);
    }

    public function updateStatus(Request $request, string $task): JsonResponse
    {
        $user = $this->currentUser($request);
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'in_progress', 'completed'])],
        ]);
        $todo = $this->visibleTasks($user)
            ->whereKey($this->resolveId($task))
            ->firstOrFail();
        $todo->status = $data['status'];
        $todo->save();

        return response()->json([
            'success' => true,
            'data' => $this->serializeTask($todo->refresh(), $user),
        ]);
    }

    public function destroy(Request $request, string $task): JsonResponse
    {
        $user = $this->currentUser($request);
        $todo = $this->ownedTask($user, $task);
        $todo->delete();

        return response()->json(['success' => true]);
    }

    private function currentUser(Request $request): User
    {
        abort_unless($request->user() instanceof User, 401, 'Sign in to continue.');

        return $request->user();
    }

    private function visibleTasks(User $user): Builder
    {
        return Todo::query()
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere('staff_id', $user->id);
            })
            ->where(function (Builder $query) use ($user): void {
                if ($user->client_id) {
                    $query->whereNull('client_id')->orWhere('client_id', $user->client_id);
                } else {
                    $query->whereNull('client_id');
                }
            });
    }

    private function ownedTask(User $user, string $identifier): Todo
    {
        return Todo::query()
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

        $id = get_id(ltrim($identifier, '#'), 'task');

        return $id > 0 ? $id : null;
    }

    /** @return array<string, mixed> */
    private function serializeTask(Todo $task, User $user): array
    {
        return [
            'id' => make_uuid((int) $task->id, 'task'),
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status,
            'priority' => $task->priority,
            'due_date' => $task->due_date?->toIso8601String(),
            'scope' => $task->client_id ? 'workspace' : 'personal',
            'can_edit' => (int) $task->user_id === (int) $user->id,
            'can_complete' => (int) $task->user_id === (int) $user->id
                || (int) $task->staff_id === (int) $user->id,
            'created_at' => $task->created_at?->toIso8601String(),
            'updated_at' => $task->updated_at?->toIso8601String(),
        ];
    }
}
