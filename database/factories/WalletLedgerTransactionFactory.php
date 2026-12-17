<?php

namespace Database\Factories;

use App\Models\WalletLedgerAccount;
use App\Models\WalletLedgerPosting;
use App\Models\WalletLedgerTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WalletLedgerTransaction>
 */
class WalletLedgerTransactionFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterCreating(function (WalletLedgerTransaction $transaction): void {
            $debitAccount = WalletLedgerAccount::factory()->create([
                'account_code' => 'factory:debit:'.Str::uuid(),
                'asset_code' => $transaction->asset_code,
                'normal_balance' => 'debit',
            ]);
            $creditAccount = WalletLedgerAccount::factory()->create([
                'account_code' => 'factory:credit:'.Str::uuid(),
                'asset_code' => $transaction->asset_code,
                'normal_balance' => 'credit',
            ]);

            WalletLedgerPosting::query()->create([
                'wallet_ledger_transaction_id' => $transaction->id,
                'wallet_ledger_account_id' => $debitAccount->id,
                'side' => 'debit',
                'amount_minor' => 100,
            ]);
            WalletLedgerPosting::query()->create([
                'wallet_ledger_transaction_id' => $transaction->id,
                'wallet_ledger_account_id' => $creditAccount->id,
                'side' => 'credit',
                'amount_minor' => 100,
            ]);

            $debitAccount->balance_minor = 100;
            $debitAccount->save();
            $creditAccount->balance_minor = 100;
            $creditAccount->save();
        });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'source' => 'factory',
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', (string) Str::uuid()),
            'asset_code' => 'NGN',
            'transaction_type' => 'test.posted',
            'description' => 'Factory ledger transaction',
            'metadata' => [],
            'actor_user_id' => null,
            'posted_at' => now(),
        ];
    }
}
