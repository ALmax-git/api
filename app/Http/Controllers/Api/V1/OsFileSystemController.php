<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FileSystemItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OsFileSystemController extends Controller
{
    private const string PrivateDisk = 'local';

    private const int DefaultQuota = 5368709120;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'parent_id' => ['nullable', 'string'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $parent = $this->resolveParent($request->user()->id, $validated['parent_id'] ?? null);
        $query = FileSystemItem::query()
            ->where('owner_id', $request->user()->id)
            ->where('parent_id', $parent?->id)
            ->orderByRaw("CASE WHEN type = 'folder' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->orderBy('id');

        return $this->paginatedItems($query->paginate(100));
    }

    public function folders(Request $request): JsonResponse
    {
        $folders = FileSystemItem::query()
            ->where('owner_id', $request->user()->id)
            ->where('type', 'folder')
            ->orderBy('path')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $folders->map(fn (FileSystemItem $item): array => $this->serializeItem($item))->values(),
        ]);
    }

    public function trash(Request $request): JsonResponse
    {
        $items = FileSystemItem::withTrashed()
            ->where('owner_id', $request->user()->id)
            ->whereNotNull('deleted_at')
            ->where(function ($query) {
                $query->whereNull('parent_id')
                    ->orWhereNotIn('parent_id', FileSystemItem::withTrashed()
                        ->select('id')
                        ->whereNotNull('deleted_at'));
            })
            ->latest('deleted_at')
            ->orderBy('id')
            ->paginate(100);

        return $this->paginatedItems($items);
    }

    public function storeFolder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => ['nullable', 'string'],
        ]);
        $name = $this->validatedName($validated['name']);
        $userId = $request->user()->id;
        $parent = $this->resolveParent($userId, $validated['parent_id'] ?? null);
        $item = DB::transaction(function () use ($userId, $parent, $name): FileSystemItem {
            User::query()->lockForUpdate()->findOrFail($userId);
            $this->ensureUniqueName($userId, $parent?->id, $name);

            return FileSystemItem::create([
                'name' => $name,
                'path' => $this->parentPath($parent),
                'type' => 'folder',
                'parent_id' => $parent?->id,
                'owner_id' => $userId,
                'size' => 0,
                'disk' => self::PrivateDisk,
                'is_public' => false,
                'is_hidden' => false,
                'is_favorite' => false,
            ]);
        });

        return response()->json(['data' => $this->serializeItem($item)], 201);
    }

    public function storeText(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => ['nullable', 'string'],
        ]);
        $name = $this->validatedName($validated['name']);
        $user = $request->user();
        $parent = $this->resolveParent($user->id, $validated['parent_id'] ?? null);
        $path = $this->newStoragePath($user->id, 'txt');

        if (! Storage::disk(self::PrivateDisk)->put($path, '')) {
            abort(500, 'The file could not be created.');
        }

        try {
            $item = DB::transaction(function () use ($user, $name, $parent, $path): FileSystemItem {
                User::query()->lockForUpdate()->findOrFail($user->id);
                $this->ensureUniqueName($user->id, $parent?->id, $name);

                return FileSystemItem::create([
                    'name' => $name,
                    'path' => $this->parentPath($parent),
                    'type' => 'file',
                    'parent_id' => $parent?->id,
                    'owner_id' => $user->id,
                    'mime_type' => 'text/plain',
                    'size' => 0,
                    'disk' => self::PrivateDisk,
                    'storage_path' => $path,
                    'hash' => hash('sha256', ''),
                    'is_public' => false,
                    'is_hidden' => false,
                    'is_favorite' => false,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk(self::PrivateDisk)->delete($path);
            throw $exception;
        }

        return response()->json(['data' => $this->serializeItem($item)], 201);
    }

    public function storeUpload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:51200'],
            'parent_id' => ['nullable', 'string'],
        ]);
        $upload = $validated['file'];
        $userId = $request->user()->id;
        $parent = $this->resolveParent($userId, $validated['parent_id'] ?? null);
        $name = $this->validatedName(basename(str_replace('\\', '/', $upload->getClientOriginalName())));
        $this->ensureUniqueName($userId, $parent?->id, $name);
        $size = (int) $upload->getSize();
        $extension = Str::lower((string) ($upload->extension() ?: $upload->getClientOriginalExtension()));
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?: '';
        $path = $this->newStoragePath($userId, $extension);

        try {
            $item = DB::transaction(function () use ($upload, $userId, $parent, $name, $size, $path): FileSystemItem {
                $user = User::query()->lockForUpdate()->findOrFail($userId);
                $this->ensureQuota($user, $size);
                $this->ensureUniqueName($userId, $parent?->id, $name);

                if (! $upload->storeAs(dirname($path), basename($path), self::PrivateDisk)) {
                    throw new \RuntimeException('The uploaded file could not be stored.');
                }

                $fullPath = Storage::disk(self::PrivateDisk)->path($path);
                $file = FileSystemItem::create([
                    'name' => $name,
                    'path' => $this->parentPath($parent),
                    'type' => 'file',
                    'parent_id' => $parent?->id,
                    'owner_id' => $userId,
                    'mime_type' => $upload->getMimeType() ?: 'application/octet-stream',
                    'size' => $size,
                    'disk' => self::PrivateDisk,
                    'storage_path' => $path,
                    'hash' => hash_file('sha256', $fullPath),
                    'is_public' => false,
                    'is_hidden' => false,
                    'is_favorite' => false,
                ]);

                $user->used_disk_size = (int) $user->used_disk_size + $size;
                $user->save();

                return $file;
            });
        } catch (Throwable $exception) {
            Storage::disk(self::PrivateDisk)->delete($path);
            throw $exception;
        }

        return response()->json(['data' => $this->serializeItem($item)], 201);
    }

    public function content(Request $request, string $item): JsonResponse
    {
        $file = $this->findOwnedItem($request->user()->id, $item);
        abort_unless($file->isFile() && $this->isEditableText($file), 415);
        $path = $this->safeStoragePath($file);
        abort_unless(Storage::disk($file->disk)->exists($path), 404);
        $content = Storage::disk($file->disk)->get($path);
        $file->hash = hash('sha256', $content);
        $file->last_accessed_at = now();
        $file->save();

        return response()->json([
            'data' => [
                'item' => $this->serializeItem($file),
                'content' => $content,
            ],
        ]);
    }

    public function updateContent(Request $request, string $item): JsonResponse
    {
        $validated = $request->validate([
            'content' => ['present', 'string', 'max:1048576'],
            'base_hash' => ['required', 'string', 'size:64'],
        ]);
        $userId = $request->user()->id;
        $oldPath = null;

        $file = DB::transaction(function () use ($userId, $item, $validated, &$oldPath): FileSystemItem|JsonResponse {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $file = $this->findOwnedItem($userId, $item, lock: true);
            abort_unless($file->isFile() && $this->isEditableText($file), 415);
            $currentPath = $this->safeStoragePath($file);
            $currentContent = Storage::disk($file->disk)->get($currentPath);
            $currentHash = hash('sha256', $currentContent);

            if (! hash_equals($currentHash, $validated['base_hash'])) {
                return response()->json([
                    'message' => 'This file changed after it was opened. Reload it before saving.',
                    'current_hash' => $currentHash,
                ], 409);
            }

            $content = $validated['content'];
            $newSize = strlen($content);
            $this->ensureQuota($user, $newSize - (int) $file->size);

            if ($file->disk !== self::PrivateDisk) {
                $oldPath = $currentPath;
                $file->disk = self::PrivateDisk;
                $file->storage_path = $this->newStoragePath($userId, 'txt');
            }

            if (! Storage::disk(self::PrivateDisk)->put($file->storage_path, $content)) {
                throw new \RuntimeException('The file could not be saved.');
            }

            $user->used_disk_size = max(0, (int) $user->used_disk_size + $newSize - (int) $file->size);
            $user->save();

            $file->size = $newSize;
            $file->hash = hash('sha256', $content);
            $file->mime_type = 'text/plain';
            $file->save();

            return $file;
        });

        if ($file instanceof JsonResponse) {
            return $file;
        }

        if ($oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return response()->json([
            'data' => [
                'item' => $this->serializeItem($file),
                'hash' => $file->hash,
            ],
        ]);
    }

    public function download(Request $request, string $item): StreamedResponse
    {
        $file = $this->findOwnedItem($request->user()->id, $item);
        abort_unless($file->isFile(), 404);
        $path = $this->safeStoragePath($file);
        abort_unless(Storage::disk($file->disk)->exists($path), 404);
        $downloadName = Str::ascii($file->name) ?: 'download';

        return Storage::disk($file->disk)->download($path, $downloadName, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function update(Request $request, string $item): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'parent_id' => ['sometimes', 'nullable', 'string'],
        ]);
        $userId = $request->user()->id;
        $file = DB::transaction(function () use ($userId, $item, $validated): FileSystemItem {
            User::query()->lockForUpdate()->findOrFail($userId);
            $file = $this->findOwnedItem($userId, $item, lock: true);
            $newName = array_key_exists('name', $validated)
                ? $this->validatedName($validated['name'])
                : $file->name;
            $parent = array_key_exists('parent_id', $validated)
                ? $this->resolveParent($userId, $validated['parent_id'])
                : $file->parent;

            if ($file->type === 'folder' && $parent) {
                $this->ensureNotDescendant($file, $parent);
            }

            $this->ensureUniqueName($userId, $parent?->id, $newName, $file->id);
            $file->name = $newName;
            $file->parent_id = $parent?->id;
            $file->path = $this->parentPath($parent);
            $file->save();

            if ($file->isFolder()) {
                $this->syncTreePaths($file, $file->path);
            }

            return $file;
        });

        return response()->json(['data' => $this->serializeItem($file->refresh())]);
    }

    public function copy(Request $request, string $item): JsonResponse
    {
        $validated = $request->validate(['parent_id' => ['nullable', 'string']]);
        $userId = $request->user()->id;
        $source = $this->findOwnedItem($userId, $item);
        $parent = $this->resolveParent($userId, $validated['parent_id'] ?? null);
        $tree = $this->collectTree($source);
        $copySize = (int) $tree->where('type', 'file')->sum('size');
        $createdPaths = [];

        try {
            $copy = DB::transaction(function () use ($userId, $source, $parent, $tree, $copySize, &$createdPaths): FileSystemItem {
                $user = User::query()->lockForUpdate()->findOrFail($userId);
                $this->ensureQuota($user, $copySize);
                $copies = [];
                $rootCopy = null;

                foreach ($tree as $sourceItem) {
                    $parentId = $sourceItem->id === $source->id
                        ? $parent?->id
                        : $copies[$sourceItem->parent_id]->id;
                    $targetName = $sourceItem->id === $source->id
                        ? $this->copyName($userId, $parentId, $sourceItem->name)
                        : $sourceItem->name;
                    $targetPath = null;

                    if ($sourceItem->isFile()) {
                        $sourcePath = $this->safeStoragePath($sourceItem);
                        abort_unless(Storage::disk($sourceItem->disk)->exists($sourcePath), 404);
                        $targetPath = $this->newStoragePath($userId, pathinfo($sourceItem->name, PATHINFO_EXTENSION));
                        $stream = Storage::disk($sourceItem->disk)->readStream($sourcePath);
                        if (! is_resource($stream)) {
                            throw new \RuntimeException('The source file could not be read.');
                        }
                        $stored = Storage::disk(self::PrivateDisk)->writeStream($targetPath, $stream);
                        fclose($stream);
                        if (! $stored) {
                            throw new \RuntimeException('The copied file could not be stored.');
                        }
                        $createdPaths[] = $targetPath;
                    }

                    $clone = FileSystemItem::create([
                        'name' => $targetName,
                        'path' => $this->parentPathById($userId, $parentId),
                        'type' => $sourceItem->type,
                        'parent_id' => $parentId,
                        'owner_id' => $userId,
                        'mime_type' => $sourceItem->mime_type,
                        'size' => $sourceItem->isFile() ? (int) $sourceItem->size : 0,
                        'disk' => self::PrivateDisk,
                        'storage_path' => $targetPath,
                        'hash' => $sourceItem->hash,
                        'is_public' => false,
                        'is_hidden' => (bool) $sourceItem->is_hidden,
                        'is_favorite' => false,
                    ]);
                    $copies[$sourceItem->id] = $clone;

                    if ($sourceItem->id === $source->id) {
                        $rootCopy = $clone;
                    }
                }

                $user->used_disk_size = (int) $user->used_disk_size + $copySize;
                $user->save();

                return $rootCopy;
            });
        } catch (Throwable $exception) {
            Storage::disk(self::PrivateDisk)->delete($createdPaths);
            throw $exception;
        }

        return response()->json(['data' => $this->serializeItem($copy)], 201);
    }

    public function destroy(Request $request, string $item): JsonResponse
    {
        $userId = $request->user()->id;

        DB::transaction(function () use ($userId, $item): void {
            User::query()->lockForUpdate()->findOrFail($userId);
            $file = $this->findOwnedItem($userId, $item, lock: true);
            $tree = $this->collectTree($file);
            foreach ($tree->reverse() as $treeItem) {
                $treeItem->delete();
            }
        });

        return response()->json(['success' => true]);
    }

    public function restore(Request $request, string $item): JsonResponse
    {
        $userId = $request->user()->id;
        $file = DB::transaction(function () use ($userId, $item): FileSystemItem {
            User::query()->lockForUpdate()->findOrFail($userId);
            $file = $this->findOwnedItem($userId, $item, withTrashed: true, lock: true);
            abort_if($file->deleted_at === null, 404);
            $parent = $file->parent_id
                ? FileSystemItem::query()->where('owner_id', $userId)->findOrFail($file->parent_id)
                : null;
            $this->ensureUniqueName($userId, $parent?->id, $file->name, $file->id);

            foreach ($this->collectTree($file, withTrashed: true) as $treeItem) {
                if ($treeItem->trashed()) {
                    $treeItem->restore();
                }
            }

            return $file;
        });

        return response()->json(['data' => $this->serializeItem($file->fresh())]);
    }

    public function purge(Request $request, string $item): JsonResponse
    {
        $file = $this->findOwnedItem($request->user()->id, $item, withTrashed: true);
        abort_if($file->deleted_at === null, 404);
        $tree = $this->collectTree($file, withTrashed: true);
        $paths = $tree->where('type', 'file')->map(fn (FileSystemItem $entry): array => [
            $entry->disk,
            $this->safeStoragePath($entry),
        ])->all();
        $bytes = (int) $tree->where('type', 'file')->sum('size');

        DB::transaction(function () use ($tree, $request, $bytes): void {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $user->used_disk_size = max(0, (int) $user->used_disk_size - $bytes);
            $user->save();

            foreach ($tree->reverse() as $treeItem) {
                $treeItem->forceDelete();
            }
        });

        foreach ($paths as [$disk, $path]) {
            Storage::disk($disk)->delete($path);
        }

        return response()->json(['success' => true]);
    }

    private function paginatedItems(LengthAwarePaginator $items): JsonResponse
    {
        return response()->json([
            'data' => collect($items->items())->map(fn (FileSystemItem $item): array => $this->serializeItem($item))->values(),
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'has_more' => $items->hasMorePages(),
            ],
        ]);
    }

    /**
     * @return array{id:string,name:string,type:string,parent_id:?string,mime_type:?string,size:int,hash:?string,path:string,updated_at:?string,deleted_at:?string,editable:bool}
     */
    private function serializeItem(FileSystemItem $item): array
    {
        return [
            'id' => make_uuid((int) $item->id, 'file_system_item'),
            'name' => $item->name,
            'type' => $item->type,
            'parent_id' => $item->parent_id ? make_uuid((int) $item->parent_id, 'file_system_item') : null,
            'mime_type' => $item->mime_type,
            'size' => (int) $item->size,
            'hash' => $item->hash,
            'path' => $this->displayPath($item),
            'updated_at' => $item->updated_at?->toISOString(),
            'deleted_at' => $item->deleted_at?->toISOString(),
            'editable' => $item->isFile() && $this->isEditableText($item),
        ];
    }

    private function findOwnedItem(int $userId, string $encodedId, bool $withTrashed = false, bool $lock = false): FileSystemItem
    {
        $id = $this->decodeId($encodedId);
        $query = $withTrashed ? FileSystemItem::withTrashed() : FileSystemItem::query();
        $query->where('owner_id', $userId)->whereKey($id);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function resolveParent(int $userId, ?string $encodedId): ?FileSystemItem
    {
        if ($encodedId === null || $encodedId === '') {
            return null;
        }

        return FileSystemItem::query()
            ->where('owner_id', $userId)
            ->where('type', 'folder')
            ->whereKey($this->decodeId($encodedId))
            ->firstOrFail();
    }

    private function decodeId(string $encodedId): int
    {
        abort_unless(preg_match('/\A[0-9a-f]+\z/i', $encodedId) === 1, 404);
        $id = get_id($encodedId, 'file_system_item');
        abort_if($id < 1, 404);

        return $id;
    }

    private function validatedName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..' || Str::contains($name, ['/', '\\'])) {
            throw ValidationException::withMessages(['name' => 'Use a file or folder name without path separators.']);
        }

        return $name;
    }

    private function ensureUniqueName(int $userId, ?int $parentId, string $name, ?int $exceptId = null): void
    {
        $query = FileSystemItem::query()
            ->where('owner_id', $userId)
            ->where('name', $name);

        $parentId === null ? $query->whereNull('parent_id') : $query->where('parent_id', $parentId);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages(['name' => 'An item with that name already exists in this folder.']);
        }
    }

    private function parentPath(?FileSystemItem $parent): string
    {
        return $parent === null ? '' : $this->displayPath($parent);
    }

    private function displayPath(FileSystemItem $item): string
    {
        $parentPath = trim((string) $item->path, '/');

        if (Str::startsWith((string) $item->path, ['/', '\\']) || preg_match('/\A[A-Za-z]:[\\\\\/]/', (string) $item->path) === 1 || preg_match('/\A\d+\z/', $parentPath) === 1) {
            $parentPath = '';
        }

        return trim($parentPath.'/'.$item->name, '/');
    }

    private function parentPathById(int $userId, ?int $parentId): string
    {
        if ($parentId === null) {
            return '';
        }

        $parent = FileSystemItem::query()->where('owner_id', $userId)->findOrFail($parentId);

        return $this->parentPath($parent);
    }

    private function ensureQuota(User $user, int $change): void
    {
        $used = (int) $user->used_disk_size;
        $limit = (int) ($user->disk_size ?? self::DefaultQuota);

        if ($change > 0 && $used + $change > $limit) {
            throw ValidationException::withMessages(['file' => 'The upload exceeds your available storage.']);
        }
    }

    private function newStoragePath(int $userId, string $extension): string
    {
        $filename = (string) Str::uuid();
        $extension = preg_replace('/[^a-z0-9]/i', '', $extension) ?: '';

        if ($extension !== '') {
            $filename .= '.'.Str::lower($extension);
        }

        return 'corex/files/'.$userId.'/'.$filename;
    }

    private function safeStoragePath(FileSystemItem $item): string
    {
        $path = (string) $item->storage_path;
        abort_unless(in_array($item->disk, ['local', 'public'], true), 404);
        abort_unless($path !== '', 404);

        if (Str::startsWith($path, ['/', '\\']) || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1) {
            $diskRoot = realpath(Storage::disk($item->disk)->path(''));
            $absolutePath = realpath($path);
            abort_unless($diskRoot !== false && $absolutePath !== false, 404);
            $rootPrefix = rtrim($diskRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            abort_unless(str_starts_with($absolutePath, $rootPrefix), 404);
            $path = substr($absolutePath, strlen($rootPrefix));
        }

        $segments = explode('/', str_replace('\\', '/', $path));
        abort_if(in_array('..', $segments, true) || in_array('.', $segments, true), 404);

        return $path;
    }

    private function isEditableText(FileSystemItem $item): bool
    {
        return (int) $item->size <= 1048576
            && in_array(Str::lower(pathinfo($item->name, PATHINFO_EXTENSION)), [
                'txt', 'md', 'csv', 'json', 'log', 'xml', 'yaml', 'yml', 'ini', 'toml',
                'html', 'css', 'js', 'ts', 'php', 'py', 'sh', 'sql',
            ], true);
    }

    private function ensureNotDescendant(FileSystemItem $item, FileSystemItem $targetParent): void
    {
        $ancestor = $targetParent;
        $visited = [];

        while ($ancestor !== null) {
            abort_if($ancestor->id === $item->id, 422, 'A folder cannot be moved inside itself.');
            abort_if(in_array($ancestor->id, $visited, true), 422, 'The folder hierarchy is invalid.');
            $visited[] = $ancestor->id;
            $ancestor = $ancestor->parent_id
                ? FileSystemItem::query()->where('owner_id', $item->owner_id)->find($ancestor->parent_id)
                : null;
        }
    }

    private function syncTreePaths(FileSystemItem $item, string $parentPath): void
    {
        $item->path = $parentPath;
        $item->save();
        $childPath = trim($parentPath.'/'.$item->name, '/');

        foreach (FileSystemItem::query()->where('owner_id', $item->owner_id)->where('parent_id', $item->id)->get() as $child) {
            $this->syncTreePaths($child, $childPath);
        }
    }

    private function collectTree(FileSystemItem $root, bool $withTrashed = false): Collection
    {
        $items = collect([$root]);
        $parentIds = [$root->id];

        while ($parentIds !== []) {
            $query = FileSystemItem::query()->where('owner_id', $root->owner_id)->whereIn('parent_id', $parentIds)->orderBy('id');
            if ($withTrashed) {
                $query->withTrashed();
            }
            $children = $query->get();
            $items = $items->concat($children);
            $parentIds = $children->pluck('id')->all();
        }

        return $items;
    }

    private function copyName(int $userId, ?int $parentId, string $name): string
    {
        $name = $this->validatedName($name);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $suffix = ' (copy)';
        $candidate = $base.$suffix.($extension ? '.'.$extension : '');
        $counter = 2;

        while (FileSystemItem::query()->where('owner_id', $userId)->where('parent_id', $parentId)->where('name', $candidate)->exists()) {
            $candidate = $base.' (copy '.$counter++.')'.($extension ? '.'.$extension : '');
        }

        return $candidate;
    }
}
