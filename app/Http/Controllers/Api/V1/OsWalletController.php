<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\WalletStatus;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\User;
use App\Models\WalletAsset;
use App\Models\WalletLedgerTransaction;
use App\Services\WalletAmountService;
use App\Services\WalletAssetBalanceService;
use App\Services\WalletTransferService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

class OsWalletController extends Controller
{
    public function index(
        Request $request,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $wallet = $walletAssets->activeUserWallet($user) ?? $user->wallet;
        } catch (DomainException) {
            $wallet = $user->wallets()
                ->where('is_default', true)
                ->where('is_active', true)
                ->where('status', WalletStatus::ACTIVE->value)
                ->orderBy('id')
                ->first();
        }

        if ($wallet === null) {
            return response()->json([
                'success' => false,
                'message' => 'An active personal wallet is required to view wallet balances.',
                'data' => null,
            ], 409);
        }

        $assets = Asset::query()
            ->whereIn('code', ['NGN', 'FADA'])
            ->where('is_active', true)
            ->orderByRaw("CASE code WHEN 'NGN' THEN 0 ELSE 1 END")
            ->get();

        if ($assets->count() !== 2) {
            return response()->json([
                'success' => false,
                'message' => 'Core-X wallet assets are not fully configured.',
                'data' => null,
            ], 503);
        }

        $walletAssetRows = WalletAsset::query()
            ->where('wallet_id', $wallet->id)
            ->whereIn('asset_id', $assets->modelKeys())
            ->get()
            ->keyBy('asset_id');

        $balances = $assets->map(function (Asset $asset) use ($walletAssetRows, $walletAssets, $amounts): array {
            $assetCode = strtoupper($asset->code);
            $walletAsset = $walletAssetRows->get($asset->id);
            $balanceUnits = $walletAsset === null
                ? 0
                : $walletAssets->balanceMinorUnits($walletAsset, $assetCode);
            $lockedUnits = $walletAsset === null
                ? 0
                : $walletAssets->balanceMinorUnits($walletAsset, $assetCode, 'locked_balance');
            $pendingUnits = $walletAsset === null
                ? 0
                : $walletAssets->balanceMinorUnits($walletAsset, $assetCode, 'pending_balance');
            $availableUnits = $walletAsset === null || $walletAsset->status?->value !== 'active'
                ? 0
                : $walletAssets->availableMinorUnits($walletAsset, $assetCode);

            return [
                'asset_id' => $asset->id,
                'asset_code' => $assetCode,
                'symbol' => $asset->symbol,
                'decimals' => $amounts->scale($assetCode),
                'balance_units' => (string) $balanceUnits,
                'available_units' => (string) $availableUnits,
                'locked_units' => (string) $lockedUnits,
                'pending_units' => (string) $pendingUnits,
                'balance_amount' => $amounts->fromMinorUnits($assetCode, $balanceUnits),
                'asset_value' => (string) $asset->value,
                'value_currency' => 'NGN',
                'is_verified' => $asset->is_verified,
                'status' => $walletAsset?->status?->value ?? 'active',
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'wallet' => [
                    'uuid' => $wallet->uuid,
                    'address' => $wallet->address,
                    'status' => $wallet->status?->value ?? (string) $wallet->status,
                ],
                'balances' => $balances,
            ],
        ]);
    }

    public function transactions(Request $request, WalletAssetBalanceService $walletAssets): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! $walletAssets->isLedgerReady()) {
            return response()->json([
                'success' => false,
                'message' => 'Wallet transaction history is temporarily unavailable while the wallet ledger is being configured.',
                'data' => null,
            ], 503);
        }

        try {
            $wallet = $walletAssets->activeUserWallet($user);
        } catch (DomainException) {
            return response()->json([
                'success' => false,
                'message' => 'An active personal wallet is required to view transaction history.',
                'data' => null,
            ], 409);
        }

        $transactions = WalletLedgerTransaction::query()
            ->whereHas('postings.account', function (Builder $query) use ($wallet): void {
                $query->where('wallet_id', $wallet->id);
            })
            ->with('postings.account:id,wallet_id,account_code')
            ->orderByDesc('posted_at')
            ->orderByDesc('id')
            ->paginate(20);

        $rows = $transactions->getCollection()->map(function (WalletLedgerTransaction $transaction) use ($wallet): array {
            $metadata = $transaction->metadata ?? [];
            $senderWalletId = isset($metadata['sender_wallet_id']) ? (int) $metadata['sender_wallet_id'] : null;
            $recipientWalletId = isset($metadata['recipient_wallet_id']) ? (int) $metadata['recipient_wallet_id'] : null;
            $operationWalletId = isset($metadata['wallet_id']) ? (int) $metadata['wallet_id'] : null;
            $counterparty = match (true) {
                $senderWalletId === $wallet->id => $metadata['recipient_label'] ?? null,
                $recipientWalletId === $wallet->id => $metadata['sender_label'] ?? null,
                default => $metadata['counterparty_label'] ?? null,
            };

            $direction = match (true) {
                $senderWalletId === $wallet->id => 'debit',
                $recipientWalletId === $wallet->id => 'credit',
                $operationWalletId === $wallet->id => in_array($transaction->transaction_type, ['wallet_funding', 'fada_airdrop_claim', 'fada_genesis'], true) ? 'credit' : 'debit',
                default => 'activity',
            };

            $amountMinor = $metadata['principal_minor']
                ?? $metadata['amount_units']
                ?? $metadata['supply_units']
                ?? 0;

            return [
                'id' => $transaction->uuid,
                'reference' => $metadata['reference']
                    ?? $metadata['paystack_reference']
                    ?? $metadata['claim_reference']
                    ?? $transaction->uuid,
                'description' => $transaction->description,
                'type' => $transaction->transaction_type,
                'direction' => $direction,
                'status' => 'success',
                'asset_code' => $transaction->asset_code,
                'amount_minor' => (string) $amountMinor,
                'fee_minor' => (string) ($metadata['fee_minor'] ?? 0),
                'vat_minor' => (string) ($metadata['vat_minor'] ?? 0),
                'fee_taxable' => (bool) ($metadata['fee_taxable'] ?? false),
                'counterparty' => $counterparty,
                'created_at' => $transaction->posted_at?->toIso8601String(),
            ];
        });

        $transactions->setCollection($rows);

        return response()->json([
            'success' => true,
            'data' => [
                'transactions' => $transactions->items(),
                'meta' => [
                    'current_page' => $transactions->currentPage(),
                    'last_page' => $transactions->lastPage(),
                    'per_page' => $transactions->perPage(),
                    'total' => $transactions->total(),
                ],
            ],
        ]);
    }

    public function transfer(
        Request $request,
        WalletAmountService $amounts,
        WalletAssetBalanceService $walletAssets,
        WalletTransferService $transfers,
    ): JsonResponse {
        $validated = $request->validate([
            'recipient' => ['required', 'string', 'max:190'],
            'amount_minor' => ['required', 'string', 'regex:/^[1-9]\d{0,18}$/D'],
            'memo' => ['nullable', 'string', 'max:140'],
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.=\-]{16,64}$/D'],
            'guard_token' => ['required', 'string', 'min:16', 'max:255'],
        ]);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! $walletAssets->isTransferReady()) {
            return response()->json([
                'success' => false,
                'message' => 'NGN wallet transfers are temporarily unavailable while wallet services are being configured.',
                'data' => null,
            ], 503);
        }

        try {
            $principalMinorUnits = $amounts->parseMinorAmount($validated['amount_minor']);
            $intent = $transfers->transfer(
                $user,
                $validated['recipient'],
                $principalMinorUnits,
                Str::lower($validated['idempotency_key']),
                $validated['guard_token'],
                $validated['memo'] ?? null,
            );
        } catch (InvalidArgumentException|OverflowException $exception) {
            throw ValidationException::withMessages([
                'amount_minor' => $exception->getMessage(),
            ]);
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'NGN transfer completed.',
            'data' => [
                'transfer' => [
                    'reference' => $intent->reference,
                    'status' => $intent->status,
                    'amount_minor' => (string) $intent->principal_minor,
                    'fee_minor' => (string) $intent->fee_minor,
                    'vat_minor' => (string) $intent->vat_minor,
                    'total_minor' => (string) $intent->total_minor,
                    'fee_taxable' => true,
                ],
            ],
        ]);
    }
}
