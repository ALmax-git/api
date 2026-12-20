<?php

namespace App\Support;

use App\Models\User;
use App\Models\XOAuthApplication;

class OAuthSubject
{
    public function forUser(User $user, XOAuthApplication $integration): string
    {
        $digest = hash_hmac(
            'sha256',
            $integration->passport_client_id."\0".$user->getAuthIdentifier(),
            (string) $integration->subject_key,
            true,
        );

        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }
}
