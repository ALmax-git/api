<?php

namespace Database\Factories;

use App\Models\WalletLedgerAccount;
use App\Models\WalletLedgerPosting;
use App\Models\WalletLedgerTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WalletLedgerPosting>
 */
class WalletLedgerPostingFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterCreating(function (WalletLedgerPosting $posting): void {
            $posting->loadMissing('account');
            $oppositeSide = $posting->side === 'credit' ? 'debit' : 'credit';
            $counterAccount = WalletLedgerAccount::factory()->create([
                'account_code' => 'factory:counter:'.Str::uuid(),
                'asset_code' => $posting->account->asset_code,
                'normal_balance' => $oppositeSide,
            ]);

            WalletLedgerPosting::query()->create([
                'wallet_ledger_transaction_id' => $posting->wallet_ledger_transaction_id,
                'wallet_ledger_account_id' => $counterAccount->id,
                'side' => $oppositeSide,
                'amount_minor' => $posting->amount_minor,
            ]);

            $posting->account->balance_minor += $posting->side === $posting->account->normal_balance
                ? $posting->amount_minor
                : -$posting->amount_minor;
            $posting->account->save();

            $counterAccount->balance_minor = $posting->amount_minor;
            $counterAccount->save();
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
            'wallet_ledger_transaction_id' => WalletLedgerTransaction::factory(),
            'wallet_ledger_account_id' => WalletLedgerAccount::factory(),
            'side' => 'credit',
            'amount_minor' => 100,
        ];
    }
}
