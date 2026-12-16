<?php

use App\Models\Client;
use App\Models\License;
use App\Models\User;
use App\Models\UserClient;
use App\Models\XApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function (User $user, string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('xconnect.user.{userId}', function (User $user, string $userId): bool {
    if (! hash_equals('com.almaxcloud.corex', (string) request()->header('XSource'))
        || ! hash_equals(make_uuid((int) $user->id, 'user'), $userId)
        || ! $user->client_id) {
        return false;
    }

    $coreX = XApp::query()
        ->where('name', 'com.almaxcloud.corex')
        ->where('is_system', true)
        ->where('status', 'published')
        ->first();
    $xConnect = XApp::query()
        ->where('name', 'com.almaxcloud.xconnect')
        ->where('is_system', true)
        ->where('status', 'published')
        ->first();

    if (! $coreX?->isInstalledAndConsentedByUser($user)
        || ! $xConnect?->isInstalledAndConsentedByUser($user)) {
        return false;
    }

    $hasClientAccess = Client::query()
        ->whereKey($user->client_id)
        ->whereNull('deleted_at')
        ->where(function (Builder $query) use ($user): void {
            $query->where('user_id', $user->id)
                ->orWhereIn('clients.id', UserClient::query()
                    ->select('client_id')
                    ->where('user_id', $user->id)
                    ->whereNull('deleted_at'));
        })
        ->exists();

    return $hasClientAccess && License::query()
        ->where('client_id', $user->client_id)
        ->where('software_id', 1)
        ->where('status', 'active')
        ->whereNotNull('activated_at')
        ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
        ->exists();
});
