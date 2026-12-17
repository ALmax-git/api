<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\WalletAsset;
use App\Models\WalletLedgerAccount;
use App\Models\WalletLedgerAsset;
use App\Models\WalletLedgerTransaction;
use App\Services\WalletAmountService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use OverflowException;

#[Signature('wallet:reconcile')]
#[Description('Compare legacy wallet balances with the ledger without changing data.')]
class WalletReconcile extends Command
{
    /** @var list<string> */
    private const array ASSET_CODES = ['NGN', 'FADA'];

    public function handle(WalletAmountService $amounts): int
    {
        foreach (['assets', 'wallet_assets', 'wallets'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Required legacy wallet table [{$table}] does not exist.");

                return self::FAILURE;
            }
        }

        $hasLedgerAccounts = Schema::hasTable('wallet_ledger_accounts');
        $hasLedgerAssets = Schema::hasTable('wallet_ledger_assets');
        $hasLedgerTransactions = Schema::hasTable('wallet_ledger_transactions');
        $registeredAssets = $hasLedgerAssets
            ? WalletLedgerAsset::query()
                ->whereIn('asset_code', self::ASSET_CODES)
                ->pluck('asset_code')
                ->map(fn (string $code): string => strtoupper($code))
                ->all()
            : [];
        $assetCodesFound = Asset::withTrashed()
            ->whereIn('code', self::ASSET_CODES)
            ->pluck('code')
            ->map(fn (string $code): string => strtoupper($code))
            ->all();
        /** @var array<string, array{wallet_id: int, asset_code: string, balance_units: int, locked_units: int, pending_units: int, row_count: int, deleted_rows: int, status: string}> $legacyTotals */
        $legacyTotals = [];
        $issues = [];
        foreach (array_diff(self::ASSET_CODES, $assetCodesFound) as $missingAssetCode) {
            $issues[] = "The {$missingAssetCode} asset is not registered in the legacy assets table.";
        }

        WalletAsset::withTrashed()
            ->with(['asset' => function (BelongsTo $relation): void {
                $relation->withTrashed();
            }])
            ->orderBy('id')
            ->chunkById(500, function (Collection $walletAssets) use ($amounts, &$legacyTotals, &$issues): void {
                foreach ($walletAssets as $walletAsset) {
                    $asset = $walletAsset->asset;
                    if ($asset === null) {
                        $issues[] = "Wallet asset row {$walletAsset->id} references a missing asset.";

                        continue;
                    }

                    $assetCode = strtoupper((string) $asset->code);
                    if (! in_array($assetCode, self::ASSET_CODES, true)) {
                        continue;
                    }

                    $key = $walletAsset->wallet_id.':'.$assetCode;
                    $legacyTotals[$key] ??= [
                        'wallet_id' => (int) $walletAsset->wallet_id,
                        'asset_code' => $assetCode,
                        'balance_units' => 0,
                        'locked_units' => 0,
                        'pending_units' => 0,
                        'row_count' => 0,
                        'deleted_rows' => 0,
                        'status' => (string) $walletAsset->getRawOriginal('status'),
                    ];

                    $legacyTotals[$key]['row_count']++;
                    $legacyTotals[$key]['deleted_rows'] += $walletAsset->trashed() ? 1 : 0;
                    if ($legacyTotals[$key]['row_count'] > 1) {
                        $issues[] = "Wallet {$walletAsset->wallet_id} has duplicate {$assetCode} wallet asset rows.";
                    }

                    foreach (['balance', 'locked_balance', 'pending_balance'] as $column) {
                        try {
                            $units = $amounts->toMinorUnits(
                                $assetCode,
                                (string) $walletAsset->getRawOriginal($column),
                                allowZero: true,
                            );
                            $target = match ($column) {
                                'balance' => 'balance_units',
                                'locked_balance' => 'locked_units',
                                default => 'pending_units',
                            };
                            $legacyTotals[$key][$target] = $this->addUnits($legacyTotals[$key][$target], $units);
                        } catch (InvalidArgumentException|OverflowException $exception) {
                            $issues[] = "Wallet asset row {$walletAsset->id} has an invalid {$assetCode} {$column}: {$exception->getMessage()}";
                        }
                    }
                }

            });

        foreach ($legacyTotals as $totals) {
            if ($totals['locked_units'] > $totals['balance_units']
                || $totals['pending_units'] > $totals['balance_units'] - $totals['locked_units']) {
                $issues[] = "Wallet {$totals['wallet_id']} {$totals['asset_code']} has locked/pending amounts above its balance.";
            }
        }

        /** @var array<string, int> $ledgerBalances */
        $ledgerBalances = [];
        if ($hasLedgerAccounts) {
            WalletLedgerAccount::query()
                ->whereNotNull('wallet_id')
                ->whereIn('asset_code', self::ASSET_CODES)
                ->orderBy('id')
                ->chunkById(500, function (Collection $accounts) use (&$ledgerBalances): void {
                    foreach ($accounts as $account) {
                        $key = $account->wallet_id.':'.strtoupper($account->asset_code);
                        $ledgerBalances[$key] = (int) $account->balance_minor;
                    }
                });
        }

        $pairKeys = array_unique([...array_keys($legacyTotals), ...array_keys($ledgerBalances)]);
        sort($pairKeys, SORT_STRING);

        $rows = [];
        $legacyByAsset = array_fill_keys(self::ASSET_CODES, 0);
        $ledgerByAsset = array_fill_keys(self::ASSET_CODES, 0);
        $mismatchCount = $hasLedgerAccounts ? 0 : null;

        foreach ($pairKeys as $key) {
            [$walletId, $assetCode] = explode(':', $key, 2);
            $legacy = $legacyTotals[$key] ?? null;
            $legacyUnits = $legacy['balance_units'] ?? 0;
            $ledgerUnits = $ledgerBalances[$key] ?? 0;
            $deltaUnits = $legacyUnits - $ledgerUnits;
            $legacyByAsset[$assetCode] = $this->addUnits($legacyByAsset[$assetCode], $legacyUnits);
            $ledgerByAsset[$assetCode] = $this->addUnits($ledgerByAsset[$assetCode], $ledgerUnits);

            if ($hasLedgerAccounts && $legacyUnits !== $ledgerUnits) {
                $mismatchCount++;
            }

            $rows[] = [
                $walletId,
                $assetCode,
                $this->formatUnits($amounts, $assetCode, $legacyUnits),
                $this->formatUnits($amounts, $assetCode, $legacy['locked_units'] ?? 0),
                $this->formatUnits($amounts, $assetCode, $legacy['pending_units'] ?? 0),
                $hasLedgerAccounts ? $this->formatUnits($amounts, $assetCode, $ledgerUnits) : 'not migrated',
                $hasLedgerAccounts ? $this->formatUnits($amounts, $assetCode, $deltaUnits) : 'not available',
                (string) ($legacy['row_count'] ?? 0),
                ($legacy['deleted_rows'] ?? 0) > 0 ? 'includes deleted row' : ($legacy['status'] ?? 'ledger only'),
            ];
        }

        $this->info('Wallet balance reconciliation (read-only)');
        if ($rows !== []) {
            $this->table(
                ['Wallet', 'Asset', 'WalletAsset balance', 'Locked', 'Pending', 'Ledger balance', 'Difference', 'Rows', 'Status'],
                $rows,
            );
        } else {
            $this->line('No NGN or FADA wallet balances were found.');
        }

        $this->line('NGN totals: WalletAsset '.$this->formatUnits($amounts, 'NGN', $legacyByAsset['NGN'])
            .' | Ledger '.($hasLedgerAccounts ? $this->formatUnits($amounts, 'NGN', $ledgerByAsset['NGN']) : 'not migrated'));
        $this->line('FADA totals: WalletAsset '.$this->formatUnits($amounts, 'FADA', $legacyByAsset['FADA'])
            .' | Ledger '.($hasLedgerAccounts ? $this->formatUnits($amounts, 'FADA', $ledgerByAsset['FADA']) : 'not migrated'));
        $this->line('Wallet/asset pairs with a balance mismatch: '.($mismatchCount ?? 'not available'));

        if (! $hasLedgerAccounts || ! $hasLedgerAssets || ! $hasLedgerTransactions) {
            $this->warn('Wallet ledger tables are not fully migrated; ledger comparisons are incomplete.');
        } else {
            $this->line('Posted ledger transactions: '.WalletLedgerTransaction::query()->count());
            $this->line('Registered NGN/FADA ledger assets: '.implode(', ', $registeredAssets));
        }

        if ($issues !== []) {
            $this->warn('Reconciliation issues:');
            foreach (array_unique($issues) as $issue) {
                $this->line(' - '.$issue);
            }
        }

        $this->comment('This command did not modify wallet balances or ledger data. Review the report before any opening-balance import.');

        return self::SUCCESS;
    }

    private function addUnits(int $total, int $amount): int
    {
        if ($amount > 0 && $total > PHP_INT_MAX - $amount) {
            throw new OverflowException('The reconciliation total exceeds the supported integer range.');
        }

        if ($amount < 0 && $total < PHP_INT_MIN - $amount) {
            throw new OverflowException('The reconciliation total exceeds the supported integer range.');
        }

        return $total + $amount;
    }

    private function formatUnits(WalletAmountService $amounts, string $assetCode, int $units): string
    {
        $negative = $units < 0;
        $digits = $negative ? substr((string) $units, 1) : (string) $units;
        $scale = $amounts->scale($assetCode);

        if ($scale === 0) {
            return ($negative ? '-' : '').$digits;
        }

        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '')
            .substr($digits, 0, -$scale)
            .'.'
            .substr($digits, -$scale);
    }
}
