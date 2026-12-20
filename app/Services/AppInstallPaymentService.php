<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\UserStatus;
use App\Enums\WalletStatus;
use App\Exceptions\WalletPaymentUnavailableException;
use App\Models\Client;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\XApp;
use App\Models\XUserInstallation;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AppInstallPaymentService
{
    public function __construct(
        private WalletAmountService $amounts,
        private WalletAssetBalanceService $walletAssets,
        private WalletGuardService $walletGuard,
        private WalletLedgerService $ledger,
    ) {}

    public function isSchemaReady(): bool
    {
        foreach ([
            'x_apps' => ['install_price_minor'],
            'x_user_installations' => [
                'purchase_amount_minor',
                'purchase_transaction_id',
                'purchase_ledger_transaction_id',
                'purchased_at',
                'is_grandfathered',
            ],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Charge new paid app installations. The caller wraps this and the
     * installation writes in one database transaction.
     *
     * @param  Collection<int, XApp>  $apps
     * @return array<int, array{purchase_amount_minor: int, purchase_transaction_id: int, purchase_ledger_transaction_id: int, purchased_at: string}>
     */
    public function chargeForApps(
        User $user,
        Collection $apps,
        ?string $guardToken,
        ?int $expectedTotalMinor,
    ): array {
        $appIds = $apps->modelKeys();
        if ($appIds === []) {
            return [];
        }

        if (! $this->isSchemaReady()) {
            throw new WalletPaymentUnavailableException('App installation pricing is not configured yet.');
        }

        // Serialize purchase attempts for one account before checking past installs.
        // This also makes the entitlement check safe when two install requests race.
        $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

        $installations = XUserInstallation::query()
            ->where('user_id', $lockedUser->getKey())
            ->whereIn('x_app_id', $appIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('x_app_id');

        $payableApps = $apps->filter(function (XApp $app) use ($installations): bool {
            $priceMinor = (int) $app->install_price_minor;
            if ($priceMinor < 0) {
                throw new DomainException('An app has an invalid installation price.');
            }

            $installation = $installations->get($app->getKey());
            $alreadyPurchased = $installation?->purchase_transaction_id !== null
                || $installation?->purchase_ledger_transaction_id !== null
                || $installation?->purchased_at !== null
                || $installation?->is_grandfathered === true;

            return $priceMinor > 0
                && ! $alreadyPurchased
                && ! $installation?->is_active;
        })->values();

        $totalMinor = 0;
        foreach ($payableApps as $app) {
            $priceMinor = (int) $app->install_price_minor;
            if ($priceMinor > PHP_INT_MAX - $totalMinor) {
                throw new DomainException('The app installation total exceeds the supported wallet range.');
            }

            $totalMinor += $priceMinor;
        }

        if ($totalMinor === 0) {
            return [];
        }

        if ($expectedTotalMinor === null) {
            throw new DomainException('Refresh the app catalog to review the current installation price.');
        }

        if ($expectedTotalMinor !== $totalMinor) {
            throw new DomainException('App installation prices changed. Refresh the catalog and review the total again.');
        }

        if (! $this->walletAssets->isLedgerReady()) {
            throw new WalletPaymentUnavailableException('NGN wallet payments are temporarily unavailable.');
        }

        if (! $this->userIsEligible($lockedUser)) {
            throw new DomainException('Verify your email and phone number and use an active account before purchasing apps.');
        }

        try {
            $senderWallet = $this->walletAssets->activeUserWallet($lockedUser);
        } catch (DomainException $exception) {
            throw new DomainException('An active personal NGN wallet is required to purchase apps.', previous: $exception);
        }

        if ($senderWallet->getKey() === 1) {
            throw new DomainException('The system treasury wallet cannot be used as a personal wallet.');
        }

        $systemClient = Client::query()->find(1);
        $recipientWallet = $systemClient?->wallet()->first();
        if (! $recipientWallet instanceof Wallet) {
            throw new WalletPaymentUnavailableException('The Core X app store wallet is not configured.');
        }

        if ($senderWallet->getKey() === $recipientWallet->getKey()) {
            throw new DomainException('The app store cannot charge the same wallet that receives app payments.');
        }

        $lockedWallets = $this->walletAssets->lockWallets([
            $senderWallet->getKey(),
            $recipientWallet->getKey(),
        ]);
        $lockedSender = $lockedWallets->firstWhere('id', $senderWallet->getKey());
        $lockedRecipient = $lockedWallets->firstWhere('id', $recipientWallet->getKey());

        if (
            $lockedSender === null
            || $lockedRecipient === null
            || (int) $lockedSender->user_id !== $lockedUser->getKey()
            || (int) $lockedRecipient->client_id !== 1
            || ! $lockedSender->is_active
            || ! $lockedRecipient->is_active
            || $lockedSender->status !== WalletStatus::ACTIVE
            || $lockedRecipient->status !== WalletStatus::ACTIVE
        ) {
            throw new WalletPaymentUnavailableException('A wallet required for app payment is unavailable.');
        }

        $ngnAsset = $this->walletAssets->asset('NGN', lockForUpdate: true);
        $senderAsset = $this->walletAssets->getOrCreate($lockedSender, $ngnAsset, lockForUpdate: true);
        $recipientAsset = $this->walletAssets->getOrCreate($lockedRecipient, $ngnAsset, lockForUpdate: true);

        if ($this->walletAssets->availableMinorUnits($senderAsset, 'NGN') < $totalMinor) {
            throw new DomainException('Your NGN wallet does not have enough available balance. Fund your wallet, then retry the installation.');
        }

        if (! $guardToken || ! $this->walletGuard->consume($lockedUser, $guardToken, 'wallet.app_install')) {
            throw new DomainException('Confirm this app purchase with your PIN, then try again.');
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
            metadata: ['role' => 'corex_app_store', 'client_id' => 1],
        );

        $receipts = [];
        foreach ($payableApps as $app) {
            $priceMinor = (int) $app->install_price_minor;
            $idempotencyKey = "user:{$lockedUser->getKey()}:app:{$app->getKey()}";
            $reference = 'corex-app-'.Str::lower(str_replace('-', '', (string) Str::uuid()));
            $appLabel = $app->tagline ?: Str::headline(Str::afterLast($app->name, '.'));
            $description = 'Core-X app installation: '.Str::limit($appLabel, 210);

            $ledgerTransaction = $this->ledger->post(
                source: 'corex.app.install',
                idempotencyKey: $idempotencyKey,
                assetCode: 'NGN',
                transactionType: 'app_installation',
                postings: [
                    [
                        'account_id' => $senderAccount->id,
                        'side' => 'debit',
                        'amount_minor' => $priceMinor,
                    ],
                    [
                        'account_id' => $recipientAccount->id,
                        'side' => 'credit',
                        'amount_minor' => $priceMinor,
                    ],
                ],
                description: $description,
                actorUserId: $lockedUser->getKey(),
                metadata: [
                    'reference' => $reference,
                    'operation' => 'app_installation',
                    'app_id' => $app->getKey(),
                    'app_namespace' => $app->name,
                    'app_name' => $appLabel,
                    'sender_user_id' => $lockedUser->getKey(),
                    'sender_label' => $lockedUser->username ?: $lockedUser->name,
                    'sender_wallet_id' => $lockedSender->id,
                    'recipient_label' => $systemClient?->name ?: 'Core X App Store',
                    'recipient_wallet_id' => $lockedRecipient->id,
                    'client_id' => 1,
                    'principal_minor' => $priceMinor,
                    'install_price_minor' => $priceMinor,
                    'fee_minor' => 0,
                    'vat_minor' => 0,
                    'currency_code' => 'NGN',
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
                'description' => $description,
                'network_fee' => '0.00',
                'type' => TransactionType::TRANSFER->value,
                'amount' => $this->amounts->fromMinorUnits('NGN', $priceMinor),
                'fiat_amount' => $this->amounts->fromMinorUnits('NGN', $priceMinor),
                'fiat_currency' => 'NGN',
                'prev_hash' => null,
                'metadata' => [
                    'wallet_operation' => 'app_installation',
                    'reference' => $reference,
                    'app_id' => $app->getKey(),
                    'app_namespace' => $app->name,
                    'app_name' => $appLabel,
                    'sender_user_id' => $lockedUser->getKey(),
                    'sender_wallet_id' => $lockedSender->id,
                    'recipient_wallet_id' => $lockedRecipient->id,
                    'client_id' => 1,
                    'principal_minor' => $priceMinor,
                    'install_price_minor' => $priceMinor,
                    'currency_code' => 'NGN',
                    'wallet_ledger_transaction_id' => $ledgerTransaction->id,
                ],
            ]);

            $this->walletAssets->debit($senderAsset, 'NGN', $priceMinor);
            $this->walletAssets->credit($recipientAsset, 'NGN', $priceMinor);

            $receipts[$app->getKey()] = [
                'purchase_amount_minor' => $priceMinor,
                'purchase_transaction_id' => $transaction->getKey(),
                'purchase_ledger_transaction_id' => $ledgerTransaction->getKey(),
                'purchased_at' => $ledgerTransaction->posted_at->toISOString(),
            ];
        }

        return $receipts;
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
