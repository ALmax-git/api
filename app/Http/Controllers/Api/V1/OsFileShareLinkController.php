<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FileShareLink;
use App\Models\FileSystemItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OsFileShareLinkController extends Controller
{
    public function store(Request $request, string $item): JsonResponse
    {
        $validated = $request->validate([
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $file = $this->findOwnedFile($request->user()->id, $item);
        $expiresAt = $validated['expires_at'] ?? now()->addDays(7);
        if (Carbon::parse($expiresAt)->greaterThan(now()->addDays(365))) {
            throw ValidationException::withMessages(['expires_at' => 'A share link can expire no more than 365 days from now.']);
        }

        $token = Str::random(64);
        $share = FileShareLink::query()->create([
            'owner_id' => $request->user()->id,
            'file_system_item_id' => $file->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'data' => [
                'id' => (string) $share->id,
                'url' => route('api.v1.os.files.share.download', ['token' => $token]),
                'expires_at' => $share->expires_at?->toISOString(),
            ],
        ], 201);
    }

    public function revoke(Request $request, string $item): JsonResponse
    {
        $file = $this->findOwnedFile($request->user()->id, $item);
        $revokedCount = FileShareLink::query()
            ->where('owner_id', $request->user()->id)
            ->where('file_system_item_id', $file->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true, 'revoked' => $revokedCount]);
    }

    public function download(string $token): StreamedResponse
    {
        $share = DB::transaction(function () use ($token): FileShareLink {
            $share = FileShareLink::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($share->isAvailable(), 404);
            $share->increment('download_count');

            return $share;
        });
        $file = FileSystemItem::query()
            ->where('owner_id', $share->owner_id)
            ->whereKey($share->file_system_item_id)
            ->firstOrFail();
        abort_unless($file->isFile() && in_array($file->disk, ['local', 'public'], true), 404);
        $path = $this->safeStoragePath($file);
        abort_unless(Storage::disk($file->disk)->exists($path), 404);

        return Storage::disk($file->disk)->download($path, Str::ascii($file->name) ?: 'download', [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function findOwnedFile(int $userId, string $encodedId): FileSystemItem
    {
        abort_unless(preg_match('/\A[0-9a-f]+\z/i', $encodedId) === 1, 404);
        $id = get_id($encodedId, 'file_system_item');
        abort_if($id < 1, 404);
        $file = FileSystemItem::query()->where('owner_id', $userId)->findOrFail($id);
        abort_unless($file->isFile() && in_array($file->disk, ['local', 'public'], true), 422, 'Only files stored in Core X can have public share links.');

        return $file;
    }

    private function safeStoragePath(FileSystemItem $item): string
    {
        $path = (string) $item->storage_path;
        abort_unless($path !== '', 404);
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
}
