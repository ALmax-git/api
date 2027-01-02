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
        string $walletScope = 'personal',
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

        if (! in_array($walletScope, ['personal', 'business'], true)) {
            throw new DomainException('Choose a valid wallet account for this transfer.');
        }

        $senderWallet = $walletScope === 'business'
            ? $this->walletAssets->activeClientWallet($user)
            : $this->walletAssets->activeUserWallet($user);
        if ($senderWallet->id === 1) {
            throw new DomainException('The system treasury wallet cannot send customer transfers.');
        }

        $recipientWallet = $this->resolveRecipientWallet($recipientIdentifier);
        if ($recipientWallet->id === $senderWallet->id) {
            throw new DomainException('Choose a different wallet for the recipient.');
        }

        $feeMinorUnits = 0;
        $vatMinorUnits = 0;
        $totalMinorUnits = $principalMinorUnits;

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
                $senderWallet->id,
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
                $walletScope,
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
                        $senderWallet->id,
                    );
                }

                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if (! $this->userIsEligible($lockedUser)) {
                    throw new DomainException('Verify your email and phone number and use an active account to transfer NGN.');
                }

                $lockedWallets = $this->walletAssets->lockWallets([$senderWallet->id, $recipientWallet->id]);
                $lockedSender = $lockedWallets->firstWhere('id', $senderWallet->id);
                $lockedRecipient = $lockedWallets->firstWhere('id', $recipientWallet->id);
                $senderIsAuthorized = $walletScope === 'business'
                    ? (int) $lockedUser->client_id === (int) $senderWallet->client_id
                        && $this->walletAssets->userCanManageClientWallet(
                            $lockedUser,
                            (int) $senderWallet->client_id,
                        )
                        && (int) $lockedSender?->client_id === (int) $senderWallet->client_id
                    : (int) $lockedSender?->user_id === (int) $lockedUser->getKey()
                        && $lockedSender?->client_id === null;

                if (
                    $lockedSender === null
                    || $lockedRecipient === null
                    || ! $senderIsAuthorized
                    || $lockedRecipient->id === $lockedSender->id
                    || $lockedSender->status !== WalletStatus::ACTIVE
                    || $lockedRecipient->status !== WalletStatus::ACTIVE
                    || ! $lockedSender->is_active
                    || ! $lockedRecipient->is_active
                ) {
                    throw new DomainException('A wallet required for this transfer is unavailable.');
                }

                $ngnAsset = $this->walletAssets->asset('NGN', lockForUpdate: true);
                $senderAsset = $this->walletAssets->getOrCreate($lockedSender, $ngnAsset, lockForUpdate: true);
                $recipientAsset = $this->walletAssets->getOrCreate($lockedRecipient, $ngnAsset, lockForUpdate: true);

                if ($this->walletAssets->availableMinorUnits($senderAsset, 'NGN') < $totalMinorUnits) {
                    throw new DomainException('Your NGN wallet does not have enough available balance for this transfer.');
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
                $reference = 'corex-'.Str::lower(str_replace('-', '', (string) Str::uuid()));
                $lockedSender->loadMissing('client:id,name');
                $senderLabel = $walletScope === 'business'
                    ? ($lockedSender->client?->name ?: 'Business wallet')
                    : ($lockedUser->username ?: $lockedUser->name);
                $lockedRecipient->loadMissing(['user:id,name,username', 'client:id,name,user_id']);
                $recipientLabel = $lockedRecipient->user?->username
                    ?: $lockedRecipient->user?->name
                    ?: $lockedRecipient->client?->name;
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
                    ],
                    description: 'Core-X NGN wallet transfer',
                    actorUserId: $lockedUser->getKey(),
                    metadata: [
                        'reference' => $reference,
                        'sender_user_id' => $lockedUser->getKey(),
                        'sender_client_id' => $lockedSender->client_id,
                        'sender_label' => $senderLabel,
                        'sender_wallet_id' => $lockedSender->id,
                        'recipient_user_id' => $lockedRecipient->user_id,
                        'recipient_client_id' => $lockedRecipient->client_id,
                        'recipient_label' => $recipientLabel,
                        'recipient_wallet_id' => $lockedRecipient->id,
                        'principal_minor' => $principalMinorUnits,
                        'fee_minor' => $feeMinorUnits,
                        'vat_minor' => $vatMinorUnits,
                        'total_minor' => $totalMinorUnits,
                        'fee_taxable' => false,
                        'wallet_scope' => $walletScope,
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
                        'sender_client_id' => $lockedSender->client_id,
                        'sender_label' => $senderLabel,
                        'sender_wallet_id' => $lockedSender->id,
                        'recipient_user_id' => $lockedRecipient->user_id,
                        'recipient_client_id' => $lockedRecipient->client_id,
                        'recipient_label' => $recipientLabel,
                        'recipient_wallet_id' => $lockedRecipient->id,
                        'principal_minor' => $principalMinorUnits,
                        'fee_minor' => $feeMinorUnits,
                        'vat_minor' => $vatMinorUnits,
                        'total_minor' => $totalMinorUnits,
                        'fee_taxable' => false,
                        'wallet_scope' => $walletScope,
                        'memo' => $memo,
                    ],
                ]);

                $this->walletAssets->debit($senderAsset, 'NGN', $totalMinorUnits);
                $this->walletAssets->credit($recipientAsset, 'NGN', $principalMinorUnits);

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
                    'metadata' => ['fee_taxable' => false, 'wallet_scope' => $walletScope],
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
                    $senderWallet->id,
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
            ->with(['user:id,name,username', 'client:id,name,user_id'])
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value)
            ->where(function ($query) use ($identifier): void {
                $query->where('address', $identifier)->orWhere('uuid', $identifier);
            })
            ->first();

        if ($wallet !== null) {
            $personalRecipientIsActive = $wallet->user_id !== null
                && $wallet->user()->where('status', UserStatus::ACTIVE->value)->exists();
            $businessRecipientIsActive = $wallet->client_id !== null && $wallet->client !== null;

            if ($wallet->id === 1 || (! $personalRecipientIsActive && ! $businessRecipientIsActive)) {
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
        int $senderWalletId,
    ): WalletTransferIntent {
        if (
            $intent->wallet_id !== $senderWalletId
            || $intent->recipient_wallet_id !== $recipientWalletId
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
