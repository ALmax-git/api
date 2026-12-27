<?php

use App\Models\Circle;
use App\Models\CircleMembership;
use App\Models\Client;
use App\Models\KycApplication;
use App\Models\License;
use App\Models\User;
use App\Models\UserClient;
use App\Models\XApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function (User $user, string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('pos.client.{clientUuid}', function (User $user, string $clientUuid): bool {
    if (! hash_equals('com.almaxcloud.corex', (string) request()->header('XSource'))) {
        return false;
    }

    $clientId = get_id($clientUuid);
    if ($clientId < 1) {
        return false;
    }

    $client = Client::query()->whereKey($clientId)->whereNull('deleted_at')->first();
    $coreX = XApp::query()->where('name', 'com.almaxcloud.corex')->where('is_system', true)->where('status', 'published')->first();
    $pos = XApp::query()->where('name', 'com.almaxcloud.pos')->where('is_system', true)->where('status', 'published')->first();
    $hasWorkspaceAccess = $client && ((int) $client->user_id === (int) $user->id
        || UserClient::query()->where('client_id', $clientId)->where('user_id', $user->id)->whereNull('deleted_at')->exists());

    return $hasWorkspaceAccess
        && $coreX?->isInstalledAndConsentedByUser($user) === true
        && $pos?->isInstalledAndConsentedByUser($user) === true;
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

Broadcast::channel('xconnect.circle.{circleUuid}.{memberUuid}', function (User $user, string $circleUuid, string $memberUuid): bool {
    if (! hash_equals('com.almaxcloud.corex', (string) request()->header('XSource'))
        || ! hash_equals(make_uuid((int) $user->getKey(), 'user'), $memberUuid)
        || ! $user->client_id) {
        return false;
    }

    $circleId = get_id($circleUuid);
    if ($circleId < 1 || ! Circle::query()->whereKey($circleId)->where('status', 'active')->exists()) {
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
        || ! $xConnect?->isInstalledAndConsentedByUser($user)
        || (! in_array((int) $user->getKey(), [1, 2], true)
            && ! $user->kycApplications()->where('status', KycApplication::Approved)->exists())
        || ! CircleMembership::query()
            ->where('circle_id', $circleId)
            ->where('user_id', $user->id)
            ->where('status', CircleMembership::Active)
            ->exists()) {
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
