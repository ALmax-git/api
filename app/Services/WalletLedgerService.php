<?php

namespace App\Services;

use App\Models\Wallet;
use App\Models\WalletLedgerAccount;
use App\Models\WalletLedgerAsset;
use App\Models\WalletLedgerPosting;
use App\Models\WalletLedgerTransaction;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;
use OverflowException;

class WalletLedgerService
{
    /**
     * Create or return an account with an immutable asset identity.
     *
     * Wallet account codes should be stable, for example `wallet:42:NGN`.
     * System accounts should use a stable code such as `system:fees:NGN`.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function createAccount(
        string $accountCode,
        string $assetCode,
        string $accountType,
        ?int $walletId = null,
        string $normalBalance = 'credit',
        bool $allowNegativeBalance = false,
        array $metadata = [],
    ): WalletLedgerAccount {
        $accountCode = strtolower(trim($accountCode));
        $assetCode = strtoupper(trim($assetCode));
        $accountType = strtolower(trim($accountType));
        $normalBalance = strtolower(trim($normalBalance));

        if (! preg_match('/^[a-z0-9][a-z0-9:._-]{0,99}$/D', $accountCode)) {
            throw new InvalidArgumentException('The ledger account code is invalid.');
        }

        if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{1,11}$/', $assetCode)) {
            throw new InvalidArgumentException('The ledger asset code is invalid.');
        }

        $asset = WalletLedgerAsset::query()
            ->whereKey($assetCode)
            ->where('is_enabled', true)
            ->first();

        if ($asset === null) {
            throw new InvalidArgumentException('The ledger asset is not registered or enabled.');
        }

        if (! preg_match('/^[a-z0-9._-]{1,32}$/', $accountType)) {
            throw new InvalidArgumentException('The ledger account type is invalid.');
        }

        if (! in_array($normalBalance, ['debit', 'credit'], true)) {
            throw new InvalidArgumentException('The ledger account normal balance must be debit or credit.');
        }

        if ($walletId !== null && ! Wallet::query()->whereKey($walletId)->exists()) {
            throw new InvalidArgumentException('The wallet does not exist.');
        }

        $attributes = [
            'account_code' => $accountCode,
            'wallet_id' => $walletId,
            'account_type' => $accountType,
            'normal_balance' => $normalBalance,
            'asset_code' => $assetCode,
            'allow_negative_balance' => $allowNegativeBalance,
            'is_active' => true,
            'metadata' => $metadata,
        ];

        try {
            $account = DB::transaction(
                fn (): WalletLedgerAccount => WalletLedgerAccount::query()->create($attributes),
                attempts: 3,
            );
        } catch (QueryException $exception) {
            $account = WalletLedgerAccount::query()
                ->where('account_code', $accountCode)
                ->first();

            if ($account === null || ! $this->accountMatches($account, $attributes)) {
                throw $exception;
            }
        }

        return $account;
    }

    /**
     * Post a balanced, single-asset journal atomically.
     *
     * The supplied postings are ordered only for storage; idempotency is based
     * on their canonical account, side, and amount values.
     *
     * @param  list<array{account_id: int, side: 'debit'|'credit', amount_minor: int}>  $postings
     * @param  array<string, mixed>  $metadata
     */
    public function post(
        string $source,
        string $idempotencyKey,
        string $assetCode,
        string $transactionType,
        array $postings,
        ?string $description = null,
        ?int $actorUserId = null,
        array $metadata = [],
    ): WalletLedgerTransaction {
        $source = strtolower(trim($source));
        $idempotencyKey = strtolower(trim($idempotencyKey));
        $assetCode = strtoupper(trim($assetCode));
        $transactionType = strtolower(trim($transactionType));

        if (! preg_match('/^[a-z0-9][a-z0-9:._-]{0,63}$/D', $source)) {
            throw new InvalidArgumentException('The ledger transaction source is invalid.');
        }

        if (! preg_match('/^[a-z0-9][a-z0-9:._-]{0,127}$/D', $idempotencyKey)) {
            throw new InvalidArgumentException('The ledger idempotency key is invalid.');
        }

        if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{1,11}$/', $assetCode)) {
            throw new InvalidArgumentException('The ledger asset code is invalid.');
        }

        if (! preg_match('/^[a-z0-9._-]{1,64}$/', $transactionType)) {
            throw new InvalidArgumentException('The ledger transaction type is invalid.');
        }

        if ($description !== null && mb_strlen($description) > 255) {
            throw new InvalidArgumentException('The ledger description cannot exceed 255 characters.');
        }

        if ($actorUserId !== null && $actorUserId < 1) {
            throw new InvalidArgumentException('The ledger actor user ID is invalid.');
        }

        $normalizedPostings = $this->normalizePostings($postings);
        $this->assertBalanced($normalizedPostings);

        $payloadHash = $this->payloadHash(
            $assetCode,
            $transactionType,
            $normalizedPostings,
            $description,
            $actorUserId,
            $metadata,
        );

        $existing = $this->findTransaction($source, $idempotencyKey);
        if ($existing !== null) {
            return $this->resolveIdempotentTransaction($existing, $payloadHash);
        }

        try {
            return DB::transaction(function () use (
                $source,
                $idempotencyKey,
                $assetCode,
                $transactionType,
                $normalizedPostings,
                $description,
                $actorUserId,
                $metadata,
                $payloadHash,
            ): WalletLedgerTransaction {
                $existing = $this->findTransaction($source, $idempotencyKey);
                if ($existing !== null) {
                    return $this->resolveIdempotentTransaction($existing, $payloadHash);
                }

                $asset = WalletLedgerAsset::query()
                    ->whereKey($assetCode)
                    ->where('is_enabled', true)
                    ->first();
                if ($asset === null) {
                    throw new InvalidArgumentException('The ledger asset is not registered or enabled.');
                }

                $accountIds = array_column($normalizedPostings, 'account_id');
                $accounts = WalletLedgerAccount::query()
                    ->whereIn('id', $accountIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($accounts->count() !== count($accountIds)) {
                    throw new InvalidArgumentException('One or more ledger accounts do not exist.');
                }

                $walletIds = $accounts->pluck('wallet_id')->filter()->unique()->values();
                if ($walletIds->isNotEmpty()) {
                    $existingWalletCount = Wallet::query()->whereIn('id', $walletIds)->count();
                    if ($existingWalletCount !== $walletIds->count()) {
                        throw new InvalidArgumentException('A ledger account refers to a missing wallet.');
                    }
                }

                $newBalances = [];
                foreach ($normalizedPostings as $posting) {
                    /** @var WalletLedgerAccount $account */
                    $account = $accounts->get($posting['account_id']);

                    if (! $account->is_active) {
                        throw new DomainException('A ledger account is inactive.');
                    }

                    if ($account->asset_code !== $assetCode) {
                        throw new InvalidArgumentException('All ledger postings must use the transaction asset.');
                    }

                    if (! in_array($account->normal_balance, ['debit', 'credit'], true)) {
                        throw new LogicException('The ledger account has an invalid normal balance.');
                    }

                    $newBalance = $this->balanceAfterPosting($account, $posting);
                    if (! $account->allow_negative_balance && $newBalance < 0) {
                        throw new DomainException('The ledger account has insufficient available balance.');
                    }

                    $newBalances[$account->id] = $newBalance;
                }

                $transaction = WalletLedgerTransaction::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'source' => $source,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'asset_code' => $assetCode,
                    'transaction_type' => $transactionType,
                    'description' => $description,
                    'metadata' => $metadata,
                    'actor_user_id' => $actorUserId,
                    'posted_at' => now(),
                ]);

                foreach ($normalizedPostings as $posting) {
                    WalletLedgerPosting::query()->create([
                        'wallet_ledger_transaction_id' => $transaction->id,
                        'wallet_ledger_account_id' => $posting['account_id'],
                        'side' => $posting['side'],
                        'amount_minor' => $posting['amount_minor'],
                    ]);
                }

                foreach ($newBalances as $accountId => $balanceMinor) {
                    /** @var WalletLedgerAccount $account */
                    $account = $accounts->get($accountId);
                    $account->balance_minor = $balanceMinor;
                    $account->save();
                }

                return $transaction->load('postings.account');
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existing = $this->findTransaction($source, $idempotencyKey);
            if ($existing === null) {
                throw $exception;
            }

            return $this->resolveIdempotentTransaction($existing, $payloadHash);
        }
    }

    /**
     * Convert an amount using the precision registered for its asset.
     */
    public function toMinorUnits(string $assetCode, string $amount): int
    {
        $asset = WalletLedgerAsset::query()
            ->whereKey(strtoupper(trim($assetCode)))
            ->where('is_enabled', true)
            ->first();

        if ($asset === null) {
            throw new InvalidArgumentException('The ledger asset is not registered or enabled.');
        }

        $assetScale = $asset->asset_scale;
        if ($assetScale < 0 || $assetScale > 18) {
            throw new InvalidArgumentException('The ledger asset scale must be between 0 and 18.');
        }

        $amount = trim($amount);
        $pattern = $assetScale === 0
            ? '/^\d+$/D'
            : '/^\d+(?:\.\d{1,'.$assetScale.'})?$/D';

        if (! preg_match($pattern, $amount)) {
            throw new InvalidArgumentException('The amount has more decimal places than the asset allows.');
        }

        [$wholePart, $fractionPart] = array_pad(explode('.', $amount, 2), 2, '');
        $wholePart = ltrim($wholePart, '0') ?: '0';
        $factor = 10 ** $assetScale;
        $maximumWholePart = (string) intdiv(PHP_INT_MAX, $factor);

        if (
            strlen($wholePart) > strlen($maximumWholePart)
            || (strlen($wholePart) === strlen($maximumWholePart) && strcmp($wholePart, $maximumWholePart) > 0)
        ) {
            throw new OverflowException('The amount exceeds the ledger integer range.');
        }

        $wholeMinorUnits = (int) $wholePart * $factor;
        $fractionMinorUnits = $assetScale === 0
            ? 0
            : (int) str_pad($fractionPart, $assetScale, '0');

        if ($fractionMinorUnits > PHP_INT_MAX - $wholeMinorUnits) {
            throw new OverflowException('The amount exceeds the ledger integer range.');
        }

        $minorUnits = $wholeMinorUnits + $fractionMinorUnits;
        if ($minorUnits < 1) {
            throw new InvalidArgumentException('The amount must be greater than zero.');
        }

        return $minorUnits;
    }

    /**
     * @param  list<array{account_id: int, side: 'debit'|'credit', amount_minor: int}>  $postings
     * @return list<array{account_id: int, side: 'debit'|'credit', amount_minor: int}>
     */
    private function normalizePostings(array $postings): array
    {
        if (count($postings) < 2) {
            throw new InvalidArgumentException('A ledger transaction requires at least two postings.');
        }

        $normalized = [];
        $seenAccountIds = [];
        foreach ($postings as $posting) {
            if (! is_array($posting)) {
                throw new InvalidArgumentException('Each ledger posting must be an array.');
            }

            $accountId = $posting['account_id'] ?? null;
            $side = $posting['side'] ?? null;
            $amountMinor = $posting['amount_minor'] ?? null;

            if (! is_int($accountId) || $accountId < 1) {
                throw new InvalidArgumentException('Each ledger posting requires a valid account ID.');
            }

            if (! in_array($side, ['debit', 'credit'], true)) {
                throw new InvalidArgumentException('Each ledger posting side must be debit or credit.');
            }

            if (! is_int($amountMinor) || $amountMinor < 1) {
                throw new InvalidArgumentException('Each ledger posting amount must be a positive integer.');
            }

            if (isset($seenAccountIds[$accountId])) {
                throw new InvalidArgumentException('A ledger account may appear only once in a transaction.');
            }

            $seenAccountIds[$accountId] = true;
            $normalized[] = [
                'account_id' => $accountId,
                'side' => $side,
                'amount_minor' => $amountMinor,
            ];
        }

        usort($normalized, function (array $left, array $right): int {
            return [$left['account_id'], $left['side']] <=> [$right['account_id'], $right['side']];
        });

        return $normalized;
    }

    /**
     * @param  list<array{account_id: int, side: 'debit'|'credit', amount_minor: int}>  $postings
     */
    private function assertBalanced(array $postings): void
    {
        $debits = 0;
        $credits = 0;

        foreach ($postings as $posting) {
            if ($posting['side'] === 'debit') {
                if ($debits > PHP_INT_MAX - $posting['amount_minor']) {
                    throw new OverflowException('The total debit amount exceeds the ledger integer range.');
                }

                $debits += $posting['amount_minor'];

                continue;
            }

            if ($credits > PHP_INT_MAX - $posting['amount_minor']) {
                throw new OverflowException('The total credit amount exceeds the ledger integer range.');
            }

            $credits += $posting['amount_minor'];
        }

        if ($debits !== $credits) {
            throw new InvalidArgumentException('Ledger debits and credits must balance exactly.');
        }
    }

    /**
     * @param  array{account_id: int, side: 'debit'|'credit', amount_minor: int}  $posting
     */
    private function balanceAfterPosting(WalletLedgerAccount $account, array $posting): int
    {
        $amountMinor = $posting['amount_minor'];
        $balanceMinor = $account->balance_minor;

        if ($posting['side'] === $account->normal_balance) {
            if ($balanceMinor > PHP_INT_MAX - $amountMinor) {
                throw new OverflowException('The ledger account balance exceeds the integer range.');
            }

            return $balanceMinor + $amountMinor;
        }

        if ($balanceMinor < PHP_INT_MIN + $amountMinor) {
            throw new OverflowException('The ledger account balance exceeds the integer range.');
        }

        return $balanceMinor - $amountMinor;
    }

    /**
     * @param  list<array{account_id: int, side: 'debit'|'credit', amount_minor: int}>  $postings
     * @param  array<string, mixed>  $metadata
     */
    private function payloadHash(
        string $assetCode,
        string $transactionType,
        array $postings,
        ?string $description,
        ?int $actorUserId,
        array $metadata,
    ): string {
        try {
            $payload = json_encode([
                'asset_code' => $assetCode,
                'transaction_type' => $transactionType,
                'postings' => $postings,
                'description' => $description,
                'actor_user_id' => $actorUserId,
                'metadata' => $this->sortAssociativeArrays($metadata),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Ledger metadata must be JSON serializable.', previous: $exception);
        }

        return hash('sha256', $payload);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function sortAssociativeArrays(array $value): array
    {
        foreach ($value as $key => $nestedValue) {
            if (is_array($nestedValue)) {
                $value[$key] = $this->sortAssociativeArrays($nestedValue);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function findTransaction(string $source, string $idempotencyKey): ?WalletLedgerTransaction
    {
        return WalletLedgerTransaction::query()
            ->where('source', $source)
            ->where('idempotency_key', $idempotencyKey)
            ->with('postings.account')
            ->first();
    }

    private function resolveIdempotentTransaction(
        WalletLedgerTransaction $transaction,
        string $payloadHash,
    ): WalletLedgerTransaction {
        if (! hash_equals($transaction->payload_hash, $payloadHash)) {
            throw new InvalidArgumentException('The idempotency key was already used with a different ledger payload.');
        }

        return $transaction;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function accountMatches(WalletLedgerAccount $account, array $attributes): bool
    {
        return $account->wallet_id === $attributes['wallet_id']
            && $account->account_type === $attributes['account_type']
            && $account->normal_balance === $attributes['normal_balance']
            && $account->asset_code === $attributes['asset_code']
            && $account->allow_negative_balance === $attributes['allow_negative_balance']
            && $account->is_active;
    }
}
