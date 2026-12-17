<?php

namespace App\Console\Commands;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Asset;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Models\WalletAsset;
use App\Models\WalletLedgerTransaction;
use App\Services\WalletAmountService;
use App\Services\WalletAssetBalanceService;
use App\Services\WalletLedgerService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

#[Signature('wallet:fada-genesis {--execute : Apply the one-time fixed FADA issuance to wallet 1.}')]
#[Description('Preview or issue the fixed 1,000,000 FADA supply to the system wallet.')]
class WalletFadaGenesis extends Command
{
    private const int SUPPLY_UNITS = 1_000_000_000_000;

    public function handle(
        WalletAmountService $amounts,
        WalletAssetBalanceService $walletAssets,
        WalletLedgerService $ledger,
    ): int {
        $fadaAsset = Asset::query()->where('code', 'FADA')->first();
        if ($fadaAsset === null) {
            $this->error('The FADA asset is not registered. Run the FadaAssetSeeder first.');

            return self::FAILURE;
        }

        $baseWallet = Wallet::query()->find(1);
        if ($baseWallet === null) {
            $this->error('Wallet 1 does not exist. FADA issuance was not applied.');

            return self::FAILURE;
        }

        if ($this->genesisExists()) {
            $this->info('The fixed FADA supply has already been issued. No changes were made.');

            return self::SUCCESS;
        }

        $existingUnits = $this->existingFadaUnits($fadaAsset, $amounts);
        if ($existingUnits !== 0) {
            $this->error('FADA balances already exist. Reconcile the supply before running genesis.');

            return self::FAILURE;
        }

        if (! $this->option('execute')) {
            $this->line('Preview: issue 1,000,000.000000 FADA to wallet 1.');
            $this->line('Run with --execute to post the one-time genesis transaction.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($amounts, $walletAssets, $ledger, $fadaAsset): void {
                $baseWallet = $walletAssets->baseWallet(lockForUpdate: true);
                $lockedAsset = Asset::query()->whereKey($fadaAsset->getKey())->lockForUpdate()->firstOrFail();

                if ($this->existingFadaUnits($lockedAsset, $amounts) !== 0 || $this->genesisExists()) {
                    throw new RuntimeException('FADA supply changed during preflight; no issuance was applied.');
                }

                $baseFadaAsset = $walletAssets->getOrCreate($baseWallet, $lockedAsset, lockForUpdate: true);
                $issuanceAccount = $ledger->createAccount(
                    accountCode: 'system:fada:issuance',
                    assetCode: 'FADA',
                    accountType: 'equity',
                    normalBalance: 'debit',
                    metadata: ['purpose' => 'fixed_supply_genesis'],
                );
                $treasuryAccount = $ledger->createAccount(
                    accountCode: "wallet:{$baseWallet->id}:fada",
                    assetCode: 'FADA',
                    accountType: 'liability',
                    walletId: $baseWallet->id,
                    normalBalance: 'credit',
                    metadata: ['role' => 'system_treasury'],
                );

                $ledgerTransaction = $ledger->post(
                    source: 'corex.fada.genesis',
                    idempotencyKey: 'fixed-supply-v1',
                    assetCode: 'FADA',
                    transactionType: 'fada_genesis',
                    postings: [
                        [
                            'account_id' => $issuanceAccount->id,
                            'side' => 'debit',
                            'amount_minor' => self::SUPPLY_UNITS,
                        ],
                        [
                            'account_id' => $treasuryAccount->id,
                            'side' => 'credit',
                            'amount_minor' => self::SUPPLY_UNITS,
                        ],
                    ],
                    description: 'Initial fixed FADA supply issued to wallet 1',
                    metadata: [
                        'wallet_id' => $baseWallet->id,
                        'counterparty_label' => 'Core-X fixed-supply issuance',
                        'supply_units' => (string) self::SUPPLY_UNITS,
                        'supply_amount' => $amounts->fromMinorUnits('FADA', self::SUPPLY_UNITS),
                        'airdrop_cap_units' => '300000000000',
                    ],
                );

                $walletAssets->credit($baseFadaAsset, 'FADA', self::SUPPLY_UNITS);

                $reference = 'corex-fada-genesis-v1';
                $transactionHash = hash('sha256', $reference.'|FADA|'.self::SUPPLY_UNITS);
                Transaction::query()->create([
                    'wallet_id' => $baseWallet->id,
                    '_wallet_id' => $baseWallet->id,
                    'asset_id' => $lockedAsset->getKey(),
                    'from_address' => 'system:fixed-supply',
                    'to_address' => $baseWallet->address,
                    'status' => TransactionStatus::SUCCESS->value,
                    'tx_ref' => $reference,
                    'hash' => $transactionHash,
                    'description' => 'Initial fixed FADA supply issued to the system treasury.',
                    'network_fee' => '0.000000000000000000',
                    'type' => TransactionType::DEPOSIT->value,
                    'amount' => $amounts->fromMinorUnits('FADA', self::SUPPLY_UNITS),
                    'prev_hash' => null,
                    'metadata' => [
                        'operation' => 'fada_genesis',
                        'counterparty_label' => 'Core-X fixed-supply issuance',
                        'is_mint' => true,
                        'wallet_ledger_transaction_id' => $ledgerTransaction->id,
                        'supply_units' => (string) self::SUPPLY_UNITS,
                        'airdrop_cap_units' => '300000000000',
                    ],
                ]);
            }, attempts: 3);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Issued 1,000,000.000000 FADA to wallet 1.');

        return self::SUCCESS;
    }

    private function genesisExists(): bool
    {
        return WalletLedgerTransaction::query()
            ->where('source', 'corex.fada.genesis')
            ->where('idempotency_key', 'fixed-supply-v1')
            ->exists();
    }

    private function existingFadaUnits(Asset $asset, WalletAmountService $amounts): int
    {
        $total = 0;
        $walletAssets = WalletAsset::withTrashed()
            ->where('asset_id', $asset->getKey())
            ->get(['balance']);

        foreach ($walletAssets as $walletAsset) {
            $units = $amounts->toMinorUnits('FADA', (string) $walletAsset->getRawOriginal('balance'), allowZero: true);
            if ($total > PHP_INT_MAX - $units) {
                throw new RuntimeException('The existing FADA supply exceeds the supported range.');
            }

            $total += $units;
        }

        return $total;
    }
}
