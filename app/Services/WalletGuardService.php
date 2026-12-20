<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletGuardConfirmation;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class WalletGuardService
{
    public const SUPPORTED_PURPOSES = [
        'wallet.transfer',
        'wallet.funding',
        'wallet.airdrop.claim',
        'wallet.app_install',
    ];

    private const TOKEN_LIFETIME_SECONDS = 120;

    /**
     * Issue a one-use, purpose-bound grant after successful PIN verification.
     *
     * @return array{token: string, expires_at: Carbon}
     */
    public function issue(User $user, string $purpose): array
    {
        if (! in_array($purpose, self::SUPPORTED_PURPOSES, true)) {
            throw new InvalidArgumentException('Unsupported wallet guard purpose.');
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = now()->addSeconds(self::TOKEN_LIFETIME_SECONDS);

        WalletGuardConfirmation::query()->create([
            'user_id' => $user->getKey(),
            'purpose' => $purpose,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
        ]);

        return [
            'token' => $token,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Atomically consume a grant so it cannot authorize a second operation.
     */
    public function consume(User $user, string $token, string $purpose): bool
    {
        if (
            ! in_array($purpose, self::SUPPORTED_PURPOSES, true)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $token)
        ) {
            return false;
        }

        $now = now();

        return WalletGuardConfirmation::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', $purpose)
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $now)
            ->update([
                'consumed_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }
}
