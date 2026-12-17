<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\UserStatus;
use App\Enums\WalletStatus;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransferIntent;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WalletTransferService
{
    public function __construct(
        private WalletAmountService $amounts,
        private WalletAssetBalanceService $walletAssets,
        private WalletFeeCalculator $fees,
        private WalletGuardService $walletGuard,
        private WalletLedgerService $ledger,
    ) {}

    public function transfer(
        User $user,
        string $recipientIdentifier,
        int $principalMinorUnits,
        string $idempotencyKey,
        string $guardToken,
        ?string $memo = null,
    ): WalletTransferIntent {
        if (! $this->walletAssets->isTransferReady()) {
            throw new DomainException('NGN wallet transfer services are not fully configured.');
        }

        if (! $this->userIsEligible($user)) {
            throw new DomainException('Verify your email and phone number and use an active account to transfer NGN.');
        }

        if ($principalMinorUnits < 1) {
            throw new DomainException('The transfer amount must be positive.');
        }

        $senderWallet = $this->walletAssets->activeUserWallet($user);
        if ($senderWallet->id === 1) {
            throw new DomainException('The system treasury wallet cannot be used as a personal wallet.');
        }

        $recipientWallet = $this->resolveRecipientWallet($recipientIdentifier);
        if ($recipientWallet->id === $senderWallet->id) {
            throw new DomainException('Choose a different wallet for the recipient.');
        }

        $feeMinorUnits = $this->fees->serviceFeeMinorUnits($principalMinorUnits);
        $vatMinorUnits = $this->fees->vatMinorUnits($feeMinorUnits);
        $totalMinorUnits = $this->fees->totalMinorUnits($principalMinorUnits, $feeMinorUnits, $vatMinorUnits);

        $existingIntent = WalletTransferIntent::query()
            ->where('user_id', $user->getKey())
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingIntent !== null) {
            return $this->returnExistingIntent(
                $existingIntent,
                $recipientWallet->id,
                $principalMinorUnits,
                $feeMinorUnits,
                $vatMinorUnits,
                $totalMinorUnits,
            );
        }

        try {
            return DB::transaction(function () use (
                $user,
                $senderWallet,
                $recipientWallet,
                $principalMinorUnits,
                $feeMinorUnits,
                $vatMinorUnits,
                $totalMinorUnits,
                $idempotencyKey,
                $guardToken,
                $memo,
            ): WalletTransferIntent {
                $existingIntent = WalletTransferIntent::query()
                    ->where('user_id', $user->getKey())
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingIntent !== null) {
                    return $this->returnExistingIntent(
                        $existingIntent,
                        $recipientWallet->id,
                        $principalMinorUnits,
                        $feeMinorUnits,
                        $vatMinorUnits,
                        $totalMinorUnits,
                    );
                }

                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if (! $this->userIsEligible($lockedUser)) {
                    throw new DomainException('Verify your email and phone number and use an active account to transfer NGN.');
                }

                $lockedWallets = $this->walletAssets->lockWallets([
                    $senderWallet->id,
                    $recipientWallet->id,
                    1,
                ]);
                $lockedSender = $lockedWallets->firstWhere('id', $senderWallet->id);
                $lockedRecipient = $lockedWallets->firstWhere('id', $recipientWallet->id);
                $treasuryWallet = $lockedWallets->firstWhere('id', 1);

                if (
                    $lockedSender === null
                    || $lockedRecipient === null
                    || $treasuryWallet === null
                    || (int) $lockedSender->user_id !== $lockedUser->getKey()
                    || (int) $lockedRecipient->user_id === $lockedUser->getKey()
                    || $lockedSender->status !== WalletStatus::ACTIVE
                    || $lockedRecipient->status !== WalletStatus::ACTIVE
                    || $treasuryWallet->status !== WalletStatus::ACTIVE
                    || ! $lockedSender->is_active
                    || ! $lockedRecipient->is_active
                    || ! $treasuryWallet->is_active
                ) {
                    throw new DomainException('A wallet required for this transfer is unavailable.');
                }

                $ngnAsset = $this->walletAssets->asset('NGN', lockForUpdate: true);
                $fadaAsset = $this->walletAssets->asset('FADA', lockForUpdate: true);
                $senderAsset = $this->walletAssets->getOrCreate($lockedSender, $ngnAsset, lockForUpdate: true);
                $recipientAsset = $this->walletAssets->getOrCreate($lockedRecipient, $ngnAsset, lockForUpdate: true);
                $treasuryAsset = $this->walletAssets->getOrCreate($treasuryWallet, $ngnAsset, lockForUpdate: true);

                if ($this->walletAssets->availableMinorUnits($senderAsset, 'NGN') < $totalMinorUnits) {
                    throw new DomainException('Your NGN wallet does not have enough available balance for this transfer and its fees.');
                }

                if (! $this->walletGuard->consume($lockedUser, $guardToken, 'wallet.transfer')) {
                    throw new DomainException('Confirm this transfer with your PIN, then try again.');
                }

                $senderAccount = $this->ledger->createAccount(
                    accountCode: "wallet:{$lockedSender->id}:ngn",
                    assetCode: 'NGN',
                    accountType: 'liability',
                    walletId: $lockedSender->id,
                    normalBalance: 'credit',
                );
                $recipientAccount = $this->ledger->createAccount(
                    accountCode: "wallet:{$lockedRecipient->id}:ngn",
                    assetCode: 'NGN',
                    accountType: 'liability',
                    walletId: $lockedRecipient->id,
                    normalBalance: 'credit',
                );
                $treasuryAccount = $this->ledger->createAccount(
                    accountCode: 'wallet:1:ngn',
                    assetCode: 'NGN',
                    accountType: 'liability',
                    walletId: 1,
                    normalBalance: 'credit',
                    metadata: ['role' => 'system_treasury'],
                );
                $vatAccount = $this->ledger->createAccount(
                    accountCode: 'system:vat-payable:ngn',
                    assetCode: 'NGN',
                    accountType: 'liability',
                    normalBalance: 'credit',
                );

                $reference = 'corex-'.Str::lower(str_replace('-', '', (string) Str::uuid()));
                $senderLabel = $lockedUser->username ?: $lockedUser->name;
                $recipientLabel = $lockedRecipient->user?->username ?: $lockedRecipient->user?->name;
                $ledgerTransaction = $this->ledger->post(
                    source: 'corex.wallet.transfer',
                    idempotencyKey: $reference,
                    assetCode: 'NGN',
                    transactionType: 'wallet_transfer',
                    postings: [
                        [
                            'account_id' => $senderAccount->id,
                            'side' => 'debit',
                            'amount_minor' => $totalMinorUnits,
                        ],
                        [
                            'account_id' => $recipientAccount->id,
                            'side' => 'credit',
                            'amount_minor' => $principalMinorUnits,
                        ],
                        [
                            'account_id' => $treasuryAccount->id,
                            'side' => 'credit',
                            'amount_minor' => $feeMinorUnits,
                        ],
                        [
                            'account_id' => $vatAccount->id,
                            'side' => 'credit',
                            'amount_minor' => $vatMinorUnits,
                        ],
                    ],
                    description: 'Core-X NGN wallet transfer',
                    actorUserId: $lockedUser->getKey(),
                    metadata: [
                        'reference' => $reference,
                        'sender_user_id' => $lockedUser->getKey(),
                        'sender_label' => $senderLabel,
                        'sender_wallet_id' => $lockedSender->id,
                        'recipient_user_id' => $lockedRecipient->user_id,
                        'recipient_label' => $recipientLabel,
                        'recipient_wallet_id' => $lockedRecipient->id,
                        'principal_minor' => $principalMinorUnits,
                        'fee_minor' => $feeMinorUnits,
                        'vat_minor' => $vatMinorUnits,
                        'total_minor' => $totalMinorUnits,
                        'fee_taxable' => true,
                        'treasury_wallet_id' => 1,
                    ],
                );

                $transaction = Transaction::query()->create([
                    'wallet_id' => $lockedSender->id,
                    '_wallet_id' => $lockedRecipient->id,
                    'asset_id' => $ngnAsset->id,
                    'from_address' => $lockedSender->address,
                    'to_address' => $lockedRecipient->address,
                    'status' => TransactionStatus::SUCCESS->value,
                    'tx_ref' => $reference,
                    'hash' => hash('sha256', $reference.'|'.$ledgerTransaction->uuid),
                    'description' => $memo ?: 'Core-X NGN wallet transfer',
                    'network_fee' => $this->amounts->fromMinorUnits('NGN', $feeMinorUnits + $vatMinorUnits),
                    'type' => TransactionType::TRANSFER->value,
                    'amount' => $this->amounts->fromMinorUnits('NGN', $principalMinorUnits),
                    'prev_hash' => null,
                    'metadata' => [
                        'wallet_operation' => 'transfer',
                        'sender_user_id' => $lockedUser->getKey(),
                        'sender_label' => $senderLabel,
                        'sender_wallet_id' => $lockedSender->id,
                        'recipient_user_id' => $lockedRecipient->user_id,
                        'recipient_label' => $recipientLabel,
                        'recipient_wallet_id' => $lockedRecipient->id,
                        'principal_minor' => $principalMinorUnits,
                        'fee_minor' => $feeMinorUnits,
                        'vat_minor' => $vatMinorUnits,
                        'total_minor' => $totalMinorUnits,
                        'fee_taxable' => true,
                        'fada_value_increment_minor' => $feeMinorUnits,
                        'memo' => $memo,
                    ],
                ]);

                $this->walletAssets->debit($senderAsset, 'NGN', $totalMinorUnits);
                $this->walletAssets->credit($recipientAsset, 'NGN', $principalMinorUnits);
                $this->walletAssets->credit($treasuryAsset, 'NGN', $feeMinorUnits);
                $this->walletAssets->addFeeAmountToFadaAssetValue($feeMinorUnits);

                return WalletTransferIntent::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'user_id' => $lockedUser->getKey(),
                    'wallet_id' => $lockedSender->id,
                    'recipient_wallet_id' => $lockedRecipient->id,
                    'asset_id' => $ngnAsset->id,
                    'idempotency_key' => $idempotencyKey,
                    'reference' => $reference,
                    'principal_minor' => $principalMinorUnits,
                    'fee_minor' => $feeMinorUnits,
                    'vat_minor' => $vatMinorUnits,
                    'total_minor' => $totalMinorUnits,
                    'status' => 'succeeded',
                    'wallet_ledger_transaction_id' => $ledgerTransaction->id,
                    'transaction_id' => $transaction->id,
                    'metadata' => ['fee_taxable' => true],
                ]);
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existingIntent = WalletTransferIntent::query()
                ->where('user_id', $user->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingIntent !== null) {
                return $this->returnExistingIntent(
                    $existingIntent,
                    $recipientWallet->id,
                    $principalMinorUnits,
                    $feeMinorUnits,
                    $vatMinorUnits,
                    $totalMinorUnits,
                );
            }

            throw $exception;
        }
    }

    private function resolveRecipientWallet(string $identifier): Wallet
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            throw new DomainException('Enter a recipient wallet address or Core-X user ID.');
        }

        $wallet = Wallet::query()
            ->with('user:id,name,username')
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value)
            ->where(function ($query) use ($identifier): void {
                $query->where('address', $identifier)->orWhere('uuid', $identifier);
            })
            ->first();

        if ($wallet !== null) {
            if ($wallet->id === 1 || ! $wallet->user()->where('status', UserStatus::ACTIVE->value)->exists()) {
                throw new DomainException('The recipient wallet is not available.');
            }

            return $wallet;
        }

        $username = ltrim($identifier, '@');
        if ($username === '' || mb_strlen($username) > 255) {
            throw new DomainException('The recipient wallet is not available.');
        }

        $recipientUser = User::query()
            ->where('username', $username)
            ->where('status', UserStatus::ACTIVE->value)
            ->first();

        if ($recipientUser === null) {
            throw new DomainException('The recipient wallet is not available.');
        }

        $recipientWallet = Wallet::query()
            ->with('user:id,name,username')
            ->where('user_id', $recipientUser->getKey())
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value)
            ->first();

        if ($recipientWallet === null || $recipientWallet->id === 1) {
            throw new DomainException('The recipient wallet is not available.');
        }

        return $recipientWallet;
    }

    private function returnExistingIntent(
        WalletTransferIntent $intent,
        int $recipientWalletId,
        int $principalMinorUnits,
        int $feeMinorUnits,
        int $vatMinorUnits,
        int $totalMinorUnits,
    ): WalletTransferIntent {
        if (
            $intent->recipient_wallet_id !== $recipientWalletId
            || $intent->principal_minor !== $principalMinorUnits
            || $intent->fee_minor !== $feeMinorUnits
            || $intent->vat_minor !== $vatMinorUnits
            || $intent->total_minor !== $totalMinorUnits
        ) {
            throw new DomainException('This idempotency key was already used for a different transfer.');
        }

        return $intent;
    }

    private function userIsEligible(User $user): bool
    {
        return $user->status === UserStatus::ACTIVE
            && filled($user->email)
            && $user->email_verified_at !== null
            && filled($user->phone_number)
            && $user->phone_verified_at !== null;
    }
}
