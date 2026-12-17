<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\UserStatus;
use App\Models\Asset;
use App\Models\FadaAirdropClaim;
use App\Models\FadaAirdropPool;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAsset;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FadaAirdropService
{
    private const string POOL_CODE = 'fada-community-30-percent';

    private const int MIN_DAILY_REWARD_UNITS = 1_000;

    /** π / 365 rounded down to six FADA decimal places. */
    private const int MAX_DAILY_REWARD_UNITS = 8_607;

    public function __construct(
        private WalletAmountService $amounts,
        private WalletAssetBalanceService $walletAssets,
        private WalletGuardService $walletGuard,
        private WalletLedgerService $ledger,
    ) {}

    /**
     * @return array<string, bool|int|string|null|array<string, int|string|null>>
     */
    public function eligibility(User $user): array
    {
        if (! $this->walletAssets->isAirdropReady()) {
            throw new DomainException('FADA airdrop services are not fully configured.');
        }

        $today = today();
        $pool = FadaAirdropPool::query()->where('pool_code', self::POOL_CODE)->firstOrFail();
        $todayClaim = FadaAirdropClaim::query()
            ->where('user_id', $user->getKey())
            ->whereDate('claim_date', $today)
            ->first();
        $yesterdayClaim = FadaAirdropClaim::query()
            ->where('user_id', $user->getKey())
            ->whereDate('claim_date', $today->copy()->subDay())
            ->first();

        $streakDays = $todayClaim?->streak_days ?? $yesterdayClaim?->streak_days ?? 0;
        $nextStreakDays = $todayClaim !== null
            ? $streakDays
            : ($yesterdayClaim === null ? 1 : $streakDays + 1);
        $remainingUnits = max(0, $pool->cap_units - $pool->distributed_units);
        $userVerified = $this->userIsEligible($user);
        $walletAvailable = false;
        $treasuryFunded = false;
        $availableRewardUnits = 0;

        if ($userVerified) {
            try {
                $wallet = $this->walletAssets->activeUserWallet($user);
                $baseWalletActive = $wallet->id !== 1 && Wallet::query()
                    ->whereKey(1)
                    ->where('is_active', true)
                    ->where('status', 'active')
                    ->exists();

                if ($baseWalletActive) {
                    $walletAvailable = true;
                    $fadaAsset = Asset::query()->where('code', 'FADA')->where('is_active', true)->first();
                    $treasuryFadaAsset = $fadaAsset === null
                        ? null
                        : WalletAsset::query()
                            ->where('wallet_id', 1)
                            ->where('asset_id', $fadaAsset->id)
                            ->first();

                    $treasuryAvailableUnits = $treasuryFadaAsset === null
                        ? 0
                        : $this->walletAssets->availableMinorUnits($treasuryFadaAsset, 'FADA');
                    $treasuryFunded = $treasuryAvailableUnits >= self::MIN_DAILY_REWARD_UNITS;
                    $availableRewardUnits = min($remainingUnits, $treasuryAvailableUnits);
                }
            } catch (DomainException) {
                $walletAvailable = false;
            }
        }

        $eligible = $userVerified
            && $walletAvailable
            && $treasuryFunded
            && $pool->is_active
            && $todayClaim === null
            && $remainingUnits >= self::MIN_DAILY_REWARD_UNITS;

        $claimableRange = $nextStreakDays >= 2 && $todayClaim === null
            ? $this->dailyRewardRange($availableRewardUnits)
            : ['minimum' => 0, 'maximum' => 0];

        $reason = match (true) {
            ! $userVerified => 'Your account, verified email, and verified phone number are required.',
            ! $walletAvailable => 'An active personal wallet and system treasury are required.',
            ! $treasuryFunded => 'The FADA treasury supply has not been initialized yet.',
            ! $pool->is_active || $remainingUnits < self::MIN_DAILY_REWARD_UNITS => 'The FADA community pool is exhausted or paused.',
            $todayClaim !== null => 'You have already checked in today.',
            $nextStreakDays < 2 => 'Check in today to start your streak. Your first reward is available after a second consecutive daily check-in.',
            default => 'Your daily FADA reward is ready.',
        };

        return [
            'eligible' => $eligible,
            'account_active' => $user->status === UserStatus::ACTIVE,
            'email_verified' => $user->email_verified_at !== null,
            'phone_verified' => $user->phone_verified_at !== null,
            'kyc_required' => false,
            'kyc_verified' => null,
            'streak_days' => $streakDays,
            'next_streak_days' => $nextStreakDays,
            'claimable_min_units' => $claimableRange['minimum'],
            'claimable_max_units' => $claimableRange['maximum'],
            'pool_cap_units' => $pool->cap_units,
            'pool_distributed_units' => $pool->distributed_units,
            'pool_remaining_units' => $remainingUnits,
            'claimed_today' => $todayClaim !== null,
            'last_claim' => $todayClaim === null ? null : [
                'amount_units' => $todayClaim->amount_units,
                'streak_days' => $todayClaim->streak_days,
                'reference' => $todayClaim->reference,
            ],
            'reason' => $reason,
        ];
    }

    public function claim(User $user, string $idempotencyKey, string $guardToken): FadaAirdropClaim
    {
        if (! $this->walletAssets->isAirdropReady()) {
            throw new DomainException('FADA airdrop services are not fully configured.');
        }

        if (! $this->userIsEligible($user)) {
            throw new DomainException('An active account with verified email and phone is required to claim FADA.');
        }

        $existingByKey = FadaAirdropClaim::query()
            ->where('user_id', $user->getKey())
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existingByKey !== null) {
            return $existingByKey;
        }

        try {
            return DB::transaction(function () use ($user, $idempotencyKey, $guardToken): FadaAirdropClaim {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if (! $this->userIsEligible($lockedUser)) {
                    throw new DomainException('An active account with verified email and phone is required to claim FADA.');
                }

                $userWallet = $this->walletAssets->activeUserWallet($lockedUser);
                if ($userWallet->id === 1) {
                    throw new DomainException('The system treasury wallet cannot claim its own airdrop.');
                }

                $lockedWallets = $this->walletAssets->lockWallets([$userWallet->id, 1]);
                $userWallet = $lockedWallets->firstWhere('id', $userWallet->id);
                $baseWallet = $lockedWallets->firstWhere('id', 1);
                if (
                    $userWallet === null
                    || $baseWallet === null
                    || (int) $userWallet->user_id !== $lockedUser->getKey()
                    || ! $userWallet->is_active
                    || $userWallet->status?->value !== 'active'
                    || ! $baseWallet->is_active
                    || $baseWallet->status?->value !== 'active'
                ) {
                    throw new DomainException('A wallet required for this airdrop is unavailable.');
                }

                $fadaAsset = $this->walletAssets->asset('FADA', lockForUpdate: true);
                $treasuryFadaAsset = $this->walletAssets->getOrCreate($baseWallet, $fadaAsset, lockForUpdate: true);
                $treasuryAvailableUnits = $this->walletAssets->availableMinorUnits($treasuryFadaAsset, 'FADA');
                if ($treasuryAvailableUnits < self::MIN_DAILY_REWARD_UNITS) {
                    throw new DomainException('The FADA treasury supply has not been initialized yet.');
                }

                $pool = FadaAirdropPool::query()
                    ->where('pool_code', self::POOL_CODE)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $pool->is_active) {
                    throw new DomainException('The FADA community airdrop is paused.');
                }

                $today = today();
                $existingToday = FadaAirdropClaim::query()
                    ->where('user_id', $lockedUser->getKey())
                    ->whereDate('claim_date', $today)
                    ->first();
                if ($existingToday !== null) {
                    throw new DomainException('You have already checked in today.');
                }

                $yesterdayClaim = FadaAirdropClaim::query()
                    ->where('user_id', $lockedUser->getKey())
                    ->whereDate('claim_date', $today->copy()->subDay())
                    ->first();
                $streakDays = $yesterdayClaim === null ? 1 : $yesterdayClaim->streak_days + 1;
                $poolRemainingUnits = max(0, $pool->cap_units - $pool->distributed_units);
                $availableRewardUnits = min($poolRemainingUnits, $treasuryAvailableUnits);

                if ($poolRemainingUnits < self::MIN_DAILY_REWARD_UNITS) {
                    throw new DomainException('The FADA community pool does not have enough units for today’s reward.');
                }

                if ($treasuryAvailableUnits < self::MIN_DAILY_REWARD_UNITS) {
                    throw new DomainException('The FADA treasury does not have enough available units for a reward.');
                }

                if (! $this->walletGuard->consume($lockedUser, $guardToken, 'wallet.airdrop.claim')) {
                    throw new DomainException('Confirm this airdrop check-in with your PIN, then try again.');
                }

                $rewardUnits = $streakDays >= 2
                    ? $this->randomDailyRewardUnits($availableRewardUnits)
                    : 0;

                $claimReference = 'fada-'.Str::lower(str_replace('-', '', (string) Str::uuid()));
                $ledgerTransaction = null;
                $legacyTransaction = null;

                if ($rewardUnits > 0) {
                    $userFadaAsset = $this->walletAssets->getOrCreate($userWallet, $fadaAsset, lockForUpdate: true);
                    $treasuryAccount = $this->ledger->createAccount(
                        accountCode: 'wallet:1:fada',
                        assetCode: 'FADA',
                        accountType: 'liability',
                        walletId: 1,
                        normalBalance: 'credit',
                        metadata: ['role' => 'system_treasury'],
                    );
                    $userAccount = $this->ledger->createAccount(
                        accountCode: "wallet:{$userWallet->id}:fada",
                        assetCode: 'FADA',
                        accountType: 'liability',
                        walletId: $userWallet->id,
                        normalBalance: 'credit',
                    );

                    $ledgerTransaction = $this->ledger->post(
                        source: 'corex.fada.airdrop',
                        idempotencyKey: $claimReference,
                        assetCode: 'FADA',
                        transactionType: 'fada_airdrop_claim',
                        postings: [
                            [
                                'account_id' => $treasuryAccount->id,
                                'side' => 'debit',
                                'amount_minor' => $rewardUnits,
                            ],
                            [
                                'account_id' => $userAccount->id,
                                'side' => 'credit',
                                'amount_minor' => $rewardUnits,
                            ],
                        ],
                        description: 'FADA community airdrop claim',
                        actorUserId: $lockedUser->getKey(),
                        metadata: [
                            'wallet_id' => $userWallet->id,
                            'counterparty_label' => 'Core-X FADA treasury',
                            'treasury_wallet_id' => 1,
                            'claim_reference' => $claimReference,
                            'amount_units' => $rewardUnits,
                            'fee_minor' => 0,
                            'vat_minor' => 0,
                            'fee_taxable' => false,
                        ],
                    );

                    $this->walletAssets->debit($treasuryFadaAsset, 'FADA', $rewardUnits);
                    $this->walletAssets->credit($userFadaAsset, 'FADA', $rewardUnits);

                    $legacyTransaction = Transaction::query()->create([
                        'wallet_id' => 1,
                        '_wallet_id' => $userWallet->id,
                        'asset_id' => $fadaAsset->id,
                        'from_address' => $baseWallet->address,
                        'to_address' => $userWallet->address,
                        'status' => TransactionStatus::SUCCESS->value,
                        'tx_ref' => $claimReference,
                        'hash' => hash('sha256', $claimReference.'|'.$ledgerTransaction->uuid),
                        'description' => 'FADA community airdrop claim',
                        'network_fee' => '0.000000000000000000',
                        'type' => TransactionType::TRANSFER->value,
                        'amount' => $this->amounts->fromMinorUnits('FADA', $rewardUnits),
                        'prev_hash' => null,
                        'metadata' => [
                            'wallet_operation' => 'fada_airdrop',
                            'counterparty_label' => 'Core-X FADA treasury',
                            'claim_reference' => $claimReference,
                            'streak_days' => $streakDays,
                            'amount_units' => $rewardUnits,
                            'fee_minor' => 0,
                            'vat_minor' => 0,
                            'fee_taxable' => false,
                        ],
                    ]);
                }

                $claim = FadaAirdropClaim::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'user_id' => $lockedUser->getKey(),
                    'pool_id' => $pool->id,
                    'wallet_id' => $userWallet->id,
                    'claim_date' => $today->toDateString(),
                    'streak_days' => $streakDays,
                    'amount_units' => $rewardUnits,
                    'idempotency_key' => $idempotencyKey,
                    'reference' => $claimReference,
                    'status' => $rewardUnits > 0 ? 'claimed' : 'streak_started',
                    'wallet_ledger_transaction_id' => $ledgerTransaction?->id,
                    'transaction_id' => $legacyTransaction?->id,
                    'metadata' => [
                        'daily_claim_min_units' => self::MIN_DAILY_REWARD_UNITS,
                        'daily_claim_max_units' => self::MAX_DAILY_REWARD_UNITS,
                        'pool_cap_units' => $pool->cap_units,
                        'fee_exempt' => true,
                    ],
                ]);

                if ($rewardUnits > 0) {
                    $pool->distributed_units += $rewardUnits;
                    $pool->save();
                }

                return $claim;
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existingByKey = FadaAirdropClaim::query()
                ->where('user_id', $user->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existingByKey !== null) {
                return $existingByKey;
            }

            $existingToday = FadaAirdropClaim::query()
                ->where('user_id', $user->getKey())
                ->whereDate('claim_date', today())
                ->first();
            if ($existingToday !== null) {
                throw new DomainException('You have already checked in today.');
            }

            throw $exception;
        }
    }

    private function userIsEligible(User $user): bool
    {
        return $user->status === UserStatus::ACTIVE
            && filled($user->email)
            && $user->email_verified_at !== null
            && filled($user->phone_number)
            && $user->phone_verified_at !== null;
    }

    /**
     * @return array{minimum: int, maximum: int}
     */
    private function dailyRewardRange(int $availableUnits): array
    {
        if ($availableUnits < self::MIN_DAILY_REWARD_UNITS) {
            return ['minimum' => 0, 'maximum' => 0];
        }

        if ($availableUnits < self::MIN_DAILY_REWARD_UNITS * 2) {
            return ['minimum' => $availableUnits, 'maximum' => $availableUnits];
        }

        $maximumUnits = min(self::MAX_DAILY_REWARD_UNITS, $availableUnits);
        if ($availableUnits - $maximumUnits < self::MIN_DAILY_REWARD_UNITS) {
            $maximumUnits = $availableUnits - self::MIN_DAILY_REWARD_UNITS;
        }

        return [
            'minimum' => self::MIN_DAILY_REWARD_UNITS,
            'maximum' => $maximumUnits,
        ];
    }

    private function randomDailyRewardUnits(int $availableUnits): int
    {
        $range = $this->dailyRewardRange($availableUnits);
        if ($range['minimum'] < 1 || $range['maximum'] < $range['minimum']) {
            throw new DomainException('The FADA community pool cannot issue a valid daily reward.');
        }

        return random_int($range['minimum'], $range['maximum']);
    }
}
