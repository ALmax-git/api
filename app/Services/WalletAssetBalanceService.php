<?php

namespace App\Services;

use App\Enums\WalletAssetStatus;
use App\Enums\WalletStatus;
use App\Models\Asset;
use App\Models\Client;
use App\Models\User;
use App\Models\UserClient;
use App\Models\Wallet;
use App\Models\WalletAsset;
use App\Models\WalletLedgerAsset;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use OverflowException;

class WalletAssetBalanceService
{
    /** @var list<string> */
    private const array REQUIRED_LEDGER_TABLES = [
        'assets',
        'wallets',
        'wallet_assets',
        'transactions',
        'wallet_ledger_assets',
        'wallet_ledger_accounts',
        'wallet_ledger_transactions',
        'wallet_ledger_postings',
        'wallet_guard_confirmations',
    ];

    public function __construct(private WalletAmountService $amounts) {}

    public function isFundingReady(): bool
    {
        return $this->isReadyForOperation(['wallet_funding_intents']);
    }

    public function isTransferReady(): bool
    {
        return $this->isReadyForOperation(['wallet_transfer_intents']);
    }

    public function isAirdropReady(): bool
    {
        return $this->isReadyForOperation(['fada_airdrop_pools', 'fada_airdrop_claims']);
    }

    public function isLedgerReady(): bool
    {
        return $this->isReadyForOperation([]);
    }

    public function asset(string $code, bool $lockForUpdate = false): Asset
    {
        $query = Asset::query()
            ->where('code', strtoupper(trim($code)))
            ->where('is_active', true);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    public function activeUserWallet(User $user, bool $lockForUpdate = false): Wallet
    {
        $query = Wallet::query()
            ->where('user_id', $user->getKey())
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value)
            ->orderBy('id')
            ->limit(2);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $wallets = $query->get();
        if ($wallets->count() !== 1) {
            throw new DomainException('An account must have exactly one active default wallet.');
        }

        return $wallets->first();
    }

    public function activeClientWallet(User $user, bool $lockForUpdate = false): Wallet
    {
        $clientId = (int) ($user->client_id ?? 0);
        $client = $clientId > 0 ? Client::query()->find($clientId) : null;

        if ($client === null || ! $this->userCanManageClientWallet($user, $client)) {
            throw new DomainException('An active workspace wallet is not available to this account.');
        }

        $query = Wallet::query()
            ->where('client_id', $client->getKey())
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value)
            ->orderBy('id')
            ->limit(2);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $wallets = $query->get();
        if ($wallets->count() !== 1) {
            throw new DomainException('The workspace must have exactly one active default wallet.');
        }

        return $wallets->first();
    }

    public function userCanManageClientWallet(User $user, Client|int $client): bool
    {
        if (is_int($client)) {
            $client = Client::query()->find($client);
        }

        if ($client === null) {
            return false;
        }

        if ((int) $client->user_id === (int) $user->getKey()) {
            return true;
        }

        return UserClient::query()
            ->where('client_id', $client->getKey())
            ->where('user_id', $user->getKey())
            ->where('is_staff', true)
            ->whereNull('deleted_at')
            ->exists();
    }

    public function baseWallet(bool $lockForUpdate = false): Wallet
    {
        $query = Wallet::query()
            ->whereKey(1)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    /**
     * Lock each wallet in stable order to reduce transfer deadlocks.
     *
     * @param  list<int>  $walletIds
     * @return Collection<int, Wallet>
     */
    public function lockWallets(array $walletIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $walletIds)));
        sort($ids, SORT_NUMERIC);

        $wallets = Wallet::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($wallets->count() !== count($ids)) {
            throw new DomainException('A wallet required for this operation is unavailable.');
        }

        return $wallets;
    }

    /**
     * Return an existing wallet asset or create an empty record. The caller
     * must already hold a lock on the owning wallet row.
     */
    public function getOrCreate(Wallet $wallet, Asset $asset, bool $lockForUpdate = false): WalletAsset
    {
        $query = WalletAsset::withTrashed()
            ->where('wallet_id', $wallet->getKey())
            ->where('asset_id', $asset->getKey())
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $walletAsset = $query->first();
        if ($walletAsset === null) {
            $walletAsset = WalletAsset::query()->create([
                'wallet_id' => $wallet->getKey(),
                'asset_id' => $asset->getKey(),
                'balance' => $this->amounts->fromMinorUnits($asset->code, 0),
                'locked_balance' => $this->amounts->fromMinorUnits($asset->code, 0),
                'pending_balance' => $this->amounts->fromMinorUnits($asset->code, 0),
                'status' => WalletAssetStatus::ACTIVE->value,
            ]);
        } elseif ($walletAsset->trashed()) {
            $walletAsset->restore();
        }

        if ($walletAsset->status === WalletAssetStatus::FROZEN) {
            throw new DomainException('This wallet asset is frozen.');
        }

        return $walletAsset;
    }

    public function balanceMinorUnits(WalletAsset $walletAsset, string $assetCode, string $column = 'balance'): int
    {
        if (! in_array($column, ['balance', 'locked_balance', 'pending_balance'], true)) {
            throw new InvalidArgumentException('The wallet asset balance column is invalid.');
        }

        $rawAmount = $walletAsset->getRawOriginal($column) ?? '0';

        return $this->amounts->toMinorUnits($assetCode, (string) $rawAmount, allowZero: true);
    }

    public function availableMinorUnits(WalletAsset $walletAsset, string $assetCode): int
    {
        $balance = $this->balanceMinorUnits($walletAsset, $assetCode);
        $locked = $this->balanceMinorUnits($walletAsset, $assetCode, 'locked_balance');
        $pending = $this->balanceMinorUnits($walletAsset, $assetCode, 'pending_balance');

        return max(0, $balance - $locked - $pending);
    }

    public function setBalanceMinorUnits(WalletAsset $walletAsset, string $assetCode, int $minorUnits): void
    {
        $walletAsset->balance = $this->amounts->fromMinorUnits($assetCode, $minorUnits);
        $walletAsset->save();
    }

    public function credit(WalletAsset $walletAsset, string $assetCode, int $minorUnits): void
    {
        if ($minorUnits < 1) {
            throw new InvalidArgumentException('A wallet credit must be positive.');
        }

        $balance = $this->balanceMinorUnits($walletAsset, $assetCode);
        if ($balance > PHP_INT_MAX - $minorUnits) {
            throw new OverflowException('The wallet balance exceeds the supported range.');
        }

        $this->setBalanceMinorUnits($walletAsset, $assetCode, $balance + $minorUnits);
    }

    public function debit(WalletAsset $walletAsset, string $assetCode, int $minorUnits): void
    {
        if ($minorUnits < 1) {
            throw new InvalidArgumentException('A wallet debit must be positive.');
        }

        if ($this->availableMinorUnits($walletAsset, $assetCode) < $minorUnits) {
            throw new DomainException('The wallet has insufficient available balance.');
        }

        $balance = $this->balanceMinorUnits($walletAsset, $assetCode);
        $this->setBalanceMinorUnits($walletAsset, $assetCode, $balance - $minorUnits);
    }

    /**
     * Add the settled NGN service fee directly to FADA's Asset.value.
     * VAT is accounted for separately and does not increase this value.
     */
    public function addFeeAmountToFadaAssetValue(int $feeNgnMinorUnits): void
    {
        if ($feeNgnMinorUnits < 1) {
            return;
        }

        $fadaAsset = $this->asset('FADA', lockForUpdate: true);
        $feeAmount = $this->amounts->fromMinorUnits('NGN', $feeNgnMinorUnits);

        DB::table('assets')
            ->where('id', $fadaAsset->getKey())
            ->increment('value', $feeAmount);
    }

    /**
     * Check schema and asset registration before an operation can move money.
     *
     * @param  list<string>  $operationTables
     */
    private function isReadyForOperation(array $operationTables): bool
    {
        foreach ([...self::REQUIRED_LEDGER_TABLES, ...$operationTables] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        $activeAssetCodes = Asset::query()
            ->whereIn('code', ['NGN', 'FADA'])
            ->where('is_active', true)
            ->where('is_verified', true)
            ->pluck('code')
            ->map(fn (string $code): string => strtoupper($code))
            ->all();
        $ledgerAssetCodes = WalletLedgerAsset::query()
            ->whereIn('asset_code', ['NGN', 'FADA'])
            ->where('is_enabled', true)
            ->pluck('asset_code')
            ->map(fn (string $code): string => strtoupper($code))
            ->all();

        sort($activeAssetCodes, SORT_STRING);
        sort($ledgerAssetCodes, SORT_STRING);

        return $activeAssetCodes === ['FADA', 'NGN']
            && $ledgerAssetCodes === ['FADA', 'NGN'];
    }
}
