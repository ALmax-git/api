<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FadaAirdropService;
use App\Services\WalletAssetBalanceService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OsWalletAirdropController extends Controller
{
    public function index(
        Request $request,
        FadaAirdropService $airdrop,
        WalletAssetBalanceService $walletAssets,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! $walletAssets->isAirdropReady()) {
            return $this->walletServicesUnavailable();
        }

        try {
            $eligibility = $airdrop->eligibility($user);
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
                'data' => null,
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data' => ['airdrop' => $eligibility],
        ]);
    }

    public function claim(
        Request $request,
        FadaAirdropService $airdrop,
        WalletAssetBalanceService $walletAssets,
    ): JsonResponse {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.=\-]{16,64}$/D'],
            'guard_token' => ['required', 'string', 'min:16', 'max:255'],
        ]);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! $walletAssets->isAirdropReady()) {
            return $this->walletServicesUnavailable();
        }

        try {
            $claim = $airdrop->claim(
                $user,
                Str::lower($validated['idempotency_key']),
                $validated['guard_token'],
            );
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
                'data' => null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $claim->amount_units > 0
                ? 'FADA airdrop reward credited.'
                : 'Your daily check-in was recorded. Continue tomorrow to earn FADA.',
            'data' => [
                'claim' => [
                    'reference' => $claim->reference,
                    'status' => $claim->status,
                    'amount_units' => (string) $claim->amount_units,
                    'streak_days' => $claim->streak_days,
                    'fee_minor' => '0',
                    'vat_minor' => '0',
                    'fee_taxable' => false,
                ],
                'airdrop' => $airdrop->eligibility($user),
            ],
        ]);
    }

    private function walletServicesUnavailable(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'FADA airdrop is temporarily unavailable while wallet services are being configured.',
            'data' => null,
        ], 503);
    }
}
