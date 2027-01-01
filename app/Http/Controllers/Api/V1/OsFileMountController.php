<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FileSystemItem;
use App\Models\FileSystemMount;
use App\Models\User;
use App\Services\FileSystemMountService;
use App\Services\GoogleDriveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class OsFileMountController extends Controller
{
    public function __construct(
        private readonly FileSystemMountService $mounts,
        private readonly GoogleDriveService $googleDrive,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => FileSystemMount::query()
                ->where('user_id', $request->user()->id)
                ->orderBy('name')
                ->get()
                ->map(fn (FileSystemMount $mount): array => $this->serializeMount($mount))
                ->values(),
            'capabilities' => [
                'sftp' => $this->mounts->supportsSftp(),
                'google_drive' => $this->googleDrive->isConfigured(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'in:webdav,sftp'],
            'endpoint' => ['nullable', 'string', 'max:2048'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'remote_path' => ['nullable', 'string', 'max:2048'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:4096'],
            'private_key' => ['nullable', 'string', 'max:16384'],
            'public_key' => ['nullable', 'string', 'max:8192'],
            'passphrase' => ['nullable', 'string', 'max:4096'],
            'host_key_fingerprint' => ['nullable', 'string', 'max:128'],
        ]);
        $provider = $validated['provider'];
        $name = $this->validatedName($validated['name']);
        try {
            $remotePath = $this->mounts->normalizeRootPath((string) ($validated['remote_path'] ?? '/'));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['remote_path' => $exception->getMessage()]);
        }
        $username = trim((string) ($validated['username'] ?? ''));

        if ($provider === 'webdav') {
            if (empty($validated['endpoint'])) {
                throw ValidationException::withMessages(['endpoint' => 'A WebDAV HTTPS URL is required.']);
            }
            try {
                $endpoint = $this->mounts->normalizeWebDavEndpoint($validated['endpoint']);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['endpoint' => $exception->getMessage()]);
            }
            $host = null;
        } else {
            if (! $this->mounts->supportsSftp()) {
                throw ValidationException::withMessages(['provider' => 'SFTP requires the PHP ssh2 extension on the Core X API server.']);
            }
            if (empty($validated['host']) || $username === '' || empty($validated['host_key_fingerprint'])) {
                throw ValidationException::withMessages(['host' => 'SFTP needs a host, username, and verified SHA-1 host fingerprint.']);
            }
            if (empty($validated['password']) && (empty($validated['private_key']) || empty($validated['public_key']))) {
                throw ValidationException::withMessages(['password' => 'Provide a password or both a private and public key.']);
            }
            $endpoint = null;
            $host = strtolower(trim($validated['host'], '[]'));
        }

        if (FileSystemMount::query()
            ->where('user_id', $request->user()->id)
            ->where('name', $name)
            ->exists()) {
            throw ValidationException::withMessages(['name' => 'A network mount with this name already exists.']);
        }

        $mount = FileSystemMount::query()->create([
            'user_id' => $request->user()->id,
            'name' => $name,
            'provider' => $provider,
            'endpoint' => $endpoint,
            'host' => $host,
            'port' => (int) ($validated['port'] ?? 22),
            'remote_path' => $remotePath,
            'username' => $username ?: null,
            'password' => $validated['password'] ?? null,
            'private_key' => $validated['private_key'] ?? null,
            'public_key' => $validated['public_key'] ?? null,
            'passphrase' => $validated['passphrase'] ?? null,
            'host_key_fingerprint' => $validated['host_key_fingerprint'] ?? null,
            'enabled' => true,
        ]);

        try {
            $this->mounts->probe($mount);
            $mount->forceFill(['last_checked_at' => now()])->save();
        } catch (Throwable $exception) {
            $mount->delete();

            return response()->json([
                'message' => $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : 'The remote storage connection could not be verified.',
            ], 422);
        }

        return response()->json(['data' => $this->serializeMount($mount->refresh())], 201);
    }

    public function destroy(Request $request, int $mount): JsonResponse
    {
        $this->findMount($request, $mount)->delete();

        return response()->json(['success' => true]);
    }

    public function items(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:2048'],
            'page_token' => ['nullable', 'string', 'max:2048'],
        ]);
        $mount = $this->findMount($request, $mount);

        try {
            $page = $this->mounts->listPage(
                $mount,
                (string) ($validated['path'] ?? ''),
                $validated['page_token'] ?? null,
            );

            return response()->json([
                'data' => $page['items'],
                'next_page_token' => $page['next_page_token'],
            ]);
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }
    }

    public function download(Request $request, int $mount): mixed
    {
        $validated = $request->validate(['path' => ['required', 'string', 'max:2048']]);
        $mount = $this->findMount($request, $mount);

        try {
            $download = $this->mounts->downloadPackage($mount, $validated['path']);
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        return response()->streamDownload(static function () use ($download): void {
            echo $download['contents'];
        }, Str::ascii($download['name']) ?: 'download', [
            'Content-Type' => $download['mime_type'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function upload(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:51200'],
            'path' => ['nullable', 'string', 'max:2048'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $mount = $this->findMount($request, $mount);
        $file = $validated['file'];
        $name = $this->validatedName($validated['name'] ?? basename(str_replace('\\', '/', $file->getClientOriginalName())));
        $path = trim((string) ($validated['path'] ?? ''), '/');
        $target = trim($path.'/'.$name, '/');

        try {
            $this->mounts->upload($mount, $target, $file->get());
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        return response()->json(['success' => true, 'path' => $target], 201);
    }

    public function storeFolder(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:2048'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $mount = $this->findMount($request, $mount);
        $target = trim(trim((string) ($validated['path'] ?? ''), '/').'/'.$this->validatedName($validated['name']), '/');

        try {
            $this->mounts->createDirectory($mount, $target);
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        return response()->json(['success' => true, 'path' => $target], 201);
    }

    public function destroyItem(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate(['path' => ['required', 'string', 'max:2048']]);
        $mount = $this->findMount($request, $mount);

        try {
            $this->mounts->delete($mount, $validated['path']);
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        return response()->json(['success' => true]);
    }

    public function renameItem(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:2048'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $mount = $this->findMount($request, $mount);

        try {
            $path = $this->mounts->rename($mount, $validated['path'], $validated['name']);
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        return response()->json(['success' => true, 'path' => $path]);
    }

    public function import(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:2048'],
            'parent_id' => ['nullable', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->user();
        $mount = $this->findMount($request, $mount);
        $fileName = $this->validatedName($validated['name'] ?? basename(str_replace('\\', '/', $validated['path'])));

        try {
            $contents = $this->mounts->download($mount, $validated['path']);
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        $parent = $this->resolveParent($user->id, $validated['parent_id'] ?? null);
        $path = 'corex/files/'.$user->id.'/'.Str::uuid().(pathinfo($fileName, PATHINFO_EXTENSION) ? '.'.Str::lower(pathinfo($fileName, PATHINFO_EXTENSION)) : '');
        try {
            $item = DB::transaction(function () use ($user, $parent, $fileName, $contents, $path): FileSystemItem {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
                $this->ensureQuota($lockedUser, strlen($contents));
                $this->ensureUniqueName($user->id, $parent?->id, $fileName);
                if (! Storage::disk('local')->put($path, $contents)) {
                    throw new RuntimeException('The imported file could not be stored.');
                }
                $absolutePath = Storage::disk('local')->path($path);
                $mimeType = function_exists('mime_content_type') ? mime_content_type($absolutePath) : false;
                $item = FileSystemItem::query()->create([
                    'name' => $fileName,
                    'path' => $parent ? trim($parent->path.'/'.$parent->name, '/') : '',
                    'type' => 'file',
                    'parent_id' => $parent?->id,
                    'owner_id' => $user->id,
                    'mime_type' => $mimeType ?: 'application/octet-stream',
                    'size' => strlen($contents),
                    'disk' => 'local',
                    'storage_path' => $path,
                    'hash' => hash('sha256', $contents),
                    'is_public' => false,
                    'is_hidden' => false,
                    'is_favorite' => false,
                ]);
                $lockedUser->used_disk_size = (int) $lockedUser->used_disk_size + strlen($contents);
                $lockedUser->save();

                return $item;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['data' => $this->serializeLocalItem($item)], 201);
    }

    public function export(Request $request, int $mount): JsonResponse
    {
        $validated = $request->validate([
            'item_id' => ['required', 'string'],
            'path' => ['nullable', 'string', 'max:2048'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $mount = $this->findMount($request, $mount);
        $itemId = $this->decodeItemId($validated['item_id']);
        $item = FileSystemItem::query()->where('owner_id', $request->user()->id)->findOrFail($itemId);
        abort_unless($item->isFile(), 422, 'Only files can be copied to a network mount.');
        abort_if((int) $item->size > 52428800, 422, 'Files larger than 50 MB cannot be transferred in this operation.');
        $path = $this->safeStoragePath($item);
        abort_unless(Storage::disk($item->disk)->exists($path), 404);
        $directory = trim((string) ($validated['path'] ?? ''), '/');
        $name = $this->validatedName($validated['name'] ?? $item->name);
        $target = trim($directory.'/'.$name, '/');

        try {
            $this->mounts->upload($mount, $target, Storage::disk($item->disk)->get($path));
        } catch (Throwable $exception) {
            return $this->mountFailure($exception);
        }

        return response()->json(['success' => true, 'path' => $target], 201);
    }

    private function findMount(Request $request, int $mount): FileSystemMount
    {
        return FileSystemMount::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($mount);
    }

    private function serializeMount(FileSystemMount $mount): array
    {
        return [
            'id' => (int) $mount->id,
            'name' => $mount->name,
            'provider' => $mount->provider,
            'endpoint' => $mount->provider === 'webdav' ? $mount->endpoint : null,
            'host' => $mount->provider === 'sftp' ? $mount->host : null,
            'remote_path' => $mount->remote_path,
            'account_email' => $mount->provider === 'google_drive' ? $mount->google_account_email : null,
            'enabled' => (bool) $mount->enabled,
            'last_checked_at' => $mount->last_checked_at?->toISOString(),
        ];
    }

    private function mountFailure(Throwable $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'The remote storage operation failed.',
        ], 502);
    }

    private function validatedName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw ValidationException::withMessages(['name' => 'Use a file or folder name without path separators.']);
        }

        return $name;
    }

    private function decodeItemId(string $encodedId): int
    {
        abort_unless(preg_match('/\A[0-9a-f]+\z/i', $encodedId) === 1, 404);
        $id = get_id($encodedId, 'file_system_item');
        abort_if($id < 1, 404);

        return $id;
    }

    private function resolveParent(int $userId, ?string $encodedId): ?FileSystemItem
    {
        if ($encodedId === null || $encodedId === '') {
            return null;
        }

        return FileSystemItem::query()
            ->where('owner_id', $userId)
            ->where('type', 'folder')
            ->whereKey($this->decodeItemId($encodedId))
            ->firstOrFail();
    }

    private function ensureUniqueName(int $userId, ?int $parentId, string $name): void
    {
        $query = FileSystemItem::query()->where('owner_id', $userId)->where('name', $name);
        $parentId === null ? $query->whereNull('parent_id') : $query->where('parent_id', $parentId);
        if ($query->exists()) {
            throw ValidationException::withMessages(['name' => 'An item with that name already exists in this folder.']);
        }
    }

    private function ensureQuota(User $user, int $change): void
    {
        $used = (int) $user->used_disk_size;
        $limit = (int) ($user->disk_size ?? 5368709120);
        if ($change > 0 && $used + $change > $limit) {
            throw ValidationException::withMessages(['file' => 'The import exceeds your available storage.']);
        }
    }

    private function safeStoragePath(FileSystemItem $item): string
    {
        $path = (string) $item->storage_path;
        abort_unless(in_array($item->disk, ['local', 'public'], true) && $path !== '', 404);
        if (str_starts_with($path, '/') || preg_match('/\A[A-Za-z]:[\\\/]/', $path) === 1) {
            $diskRoot = realpath(Storage::disk($item->disk)->path(''));
            $absolutePath = realpath($path);
            abort_unless($diskRoot !== false && $absolutePath !== false
                && str_starts_with($absolutePath, rtrim($diskRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR), 404);
            $path = substr($absolutePath, strlen(rtrim($diskRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR));
        }
        abort_if(in_array('..', explode('/', str_replace('\\', '/', $path)), true), 404);

        return $path;
    }

    private function serializeLocalItem(FileSystemItem $item): array
    {
        return [
            'id' => make_uuid((int) $item->id, 'file_system_item'),
            'name' => $item->name,
            'type' => $item->type,
            'parent_id' => $item->parent_id ? make_uuid((int) $item->parent_id, 'file_system_item') : null,
            'mime_type' => $item->mime_type,
            'size' => (int) $item->size,
            'hash' => $item->hash,
            'path' => trim($item->path.'/'.$item->name, '/'),
            'updated_at' => $item->updated_at?->toISOString(),
            'remote' => false,
        ];
    }
}
