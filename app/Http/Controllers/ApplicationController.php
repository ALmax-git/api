<?php

namespace App\Http\Controllers;

use App\Enums\TransactionStatus;
use App\Enums\TxContractFinalAction;
use App\Enums\TxContractStatus;
use App\Enums\TxContractType;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractFile;
use App\Models\FileSystemItem;
use App\Models\Transaction;
use App\Models\TxContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ApplicationController extends Controller
{
    public function activation(Request $request, string $namespace)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated user...',
            ], 401);
        }

        $validated = $request->validate([
            'billing_cycle' => ['nullable', 'in:monthly,yearly'],
            'capabilities' => ['nullable', 'array'],
            'capabilities.*.id' => ['nullable'],
            'capabilities.*.namespace' => ['nullable', 'string'],
            'capabilities.*.name' => ['nullable', 'string'],
            'capabilities.*.pricingModel' => ['nullable', 'string'],
            'capabilities.*.price' => ['nullable', 'array'],
            'capabilities.*.amount' => ['nullable', 'numeric', 'min:0'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $billingCycle = $validated['billing_cycle'] ?? $request->input('billing_cycle', 'monthly');
        $capabilities = $validated['capabilities'] ?? $request->input('capabilities', []);
        $totalAmount = (float) ($validated['total_amount'] ?? $request->input('total_amount', 0));

        if ($totalAmount <= 0 && ! empty($capabilities)) {
            $totalAmount = collect($capabilities)->sum(function ($cap) use ($billingCycle) {
                if (isset($cap['amount']) && is_numeric($cap['amount'])) {
                    return (float) $cap['amount'];
                }
                return (float) ($cap['price'][$billingCycle] ?? $cap['price']['monthly'] ?? 0);
            });
        }

        $clientId = $user->client_id ?? $user->client?->id;
        $walletId = $user->client?->wallet?->id;
        $counterpartyWalletId = 1;
        $ngnAsset = Asset::where('code', 'NGN')->first();

        if (! $walletId || ! $ngnAsset) {
            return response()->json([
                'success' => false,
                'message' => 'Missing user wallet or NGN asset configuration.',
            ], 422);
        }

        $tx = generate_tx_ref();
        $activationUrl = "https://almaxcloud.com/license/activate/{$tx}";
        $disk = config('filesystems.default', 'local');

        $record = DB::transaction(function () use (
            $user,
            $clientId,
            $walletId,
            $counterpartyWalletId,
            $ngnAsset,
            $namespace,
            $billingCycle,
            $capabilities,
            $totalAmount,
            $tx,
            $activationUrl,
            $disk,
            $validated
        ) {
            $now = now()->toIso8601String();

            // 1. Create Contract with capabilities & prices stored inside conditions
            $contract = Contract::create([
                'client_id' => $clientId,
                'user_id' => $user->id,
                'title' => "Activation Contract — {$namespace}",
                'description' => $validated['notes'] ?? "Capability activation inquiry for {$namespace} ({$billingCycle}).",
                'requires_verification' => true,
                'verified' => false,
                'conditions' => [
                    'application_namespace' => $namespace,
                    'billing_cycle' => $billingCycle,
                    'currency' => 'NGN',
                    'total_amount' => $totalAmount,
                    'activation_url' => $activationUrl,
                    'capabilities' => $capabilities,
                ],
                'events_log' => [
                    [
                        'event' => 'contract_created',
                        'tx_ref' => $tx,
                        'actor_id' => $user->id,
                        'timestamp' => $now,
                    ],
                ],
                'system_signature' => hash('sha256', $tx . '|' . $user->id . '|' . $namespace),
                'status' => Contract::STATUS_SENT,
            ]);

            // 2. Build license payload and save as FileSystemItem
            $licensePayload = [
                'license_key' => 'LIC-' . strtoupper(Str::random(16)),
                'tx_ref' => $tx,
                'activation_url' => $activationUrl,
                'application_namespace' => $namespace,
                'user_id' => $user->id,
                'client_id' => $clientId,
                'billing_cycle' => $billingCycle,
                'currency' => 'NGN',
                'amount' => $totalAmount,
                'capabilities' => $capabilities,
                'issued_at' => $now,
            ];

            $jsonContent = json_encode($licensePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $fileName = "license_{$namespace}_{$tx}.json";
            $storagePath = "licenses/{$user->id}/{$fileName}";

            Storage::disk($disk)->put($storagePath, $jsonContent);

            $fileSystemItem = FileSystemItem::create([
                'name' => $fileName,
                'path' => "/licenses/{$fileName}",
                'type' => 'file',
                'parent_id' => null,
                'owner_id' => $user->id,
                'mime_type' => 'application/json',
                'size' => strlen($jsonContent),
                'metadata' => [
                    'kind' => 'license',
                    'tx_ref' => $tx,
                    'contract_id' => $contract->id,
                    'application_namespace' => $namespace,
                ],
                'disk' => $disk,
                'storage_path' => $storagePath,
                'thumbnail_path' => null,
                'hash' => hash('sha256', $jsonContent),
                'is_public' => false,
                'is_hidden' => false,
                'is_favorite' => false,
                'last_accessed_at' => now(),
            ]);

            // 3. Link Contract and FileSystemItem via ContractFile
            $contractFile = ContractFile::create([
                'contract_id' => $contract->id,
                'file_system_item_id' => $fileSystemItem->id,
                'user_id' => $user->id,
            ]);
            $meta = [
                'kind' => 'license',
                'tx_ref' => $tx,
                'contract_id' => $contract->id,
                'application_namespace' => $namespace,
            ];
            $transaction = Transaction::create(
                [
                    'wallet_id'     => $walletId,
                    '_wallet_id'    => 1,
                    'asset_id'      => 1,
                    'amount'        => $totalAmount,
                    'status'        => TransactionStatus::PENDING->value,
                    'tx_ref'        => $tx,
                    'hash'          => $this->make_hash([$totalAmount, Client::find(1)->wallet->address, $user->client?->wallet->address, $meta, now()]) . $tx,
                    'description'   => [
                        'kind' => 'license',
                        'tx_ref' => $tx,
                        'contract_id' => $contract->id,
                        'application_namespace' => $namespace,
                    ],
                ]
            );
            // 4. Create TxContract record
            $txContract = TxContract::create([
                'tx_ref' => $transaction->id,
                '_tx_ref' => 'await',
                'model' => Contract::class,
                'model_id' => $contract->id,
                'wallet_id' => $walletId,
                '_wallet_id' => $counterpartyWalletId,
                'asset_id' => $ngnAsset->id,
                'initiator_id' => $user->id,
                'counterparty_id' => $user->id,
                'hash' => hash('sha256', $tx . '|' . $contract->id . '|' . $totalAmount),
                'amount' => $totalAmount,
                'description' => "License activation for {$namespace} (Ref: {$tx})",
                'contract_type' => TxContractType::SUBSCRIPTION ?? TxContractType::cases()[0],
                'status' => TxContractStatus::PENDING ?? TxContractStatus::cases()[0],
                'deal_end_at' => now()->addDays(7),
                'on_deal_auto_end' => 'rollback',
                'final_action' => TxContractFinalAction::MANUAL ?? TxContractFinalAction::cases()[0],
                'requires_verification' => true,
                'system_signature' => hash('sha256', 'tx_contract|' . $tx . '|' . $fileSystemItem->id),
                'conditions' => [
                    'contract_id' => $contract->id,
                    'contract_file_id' => $contractFile->id,
                    'file_system_item_id' => $fileSystemItem->id,
                    'activation_url' => $activationUrl,
                    'capabilities' => $capabilities,
                ],
                'verified' => false,
                'events_log' => [
                    [
                        'event' => 'tx_contract_initiated',
                        'tx_ref' => $tx,
                        'amount' => $totalAmount,
                        'timestamp' => $now,
                    ],
                ],
            ]);

            return compact('contract', 'fileSystemItem', 'contractFile', 'txContract', 'licensePayload');
        });

        // 5. Send activation email containing almaxcloud.com/license/activate/{$tx}
        $subject = "Activate Your {$namespace} License ({$tx})";

        $content = <<<HTML
                        <div style="font-family:Arial,sans-serif; color:#334155; line-height:1.7; max-width:600px; margin:auto;">

                            <h2 style="color:#0891b2;">Thank you for choosing Core-X!</h2>

                            <p>Hello {$user->name},</p>

                            <p>
                                Thank you for choosing Core-X as your business infrastructure.
                                We're excited to have you on board and look forward to supporting
                                your business journey.
                            </p>

                            <p>Your transaction has been successfully received. Below are your subscription details:</p>

                            <p>
                                <strong>Transaction ID:</strong> {$tx}<br>
                                <strong>Namespace:</strong> {$namespace}<br>
                                <strong>Billing Cycle:</strong> {$billingCycle}<br>
                                <strong>Total Amount:</strong> {$totalAmount}
                            </p>

                            <h3 style="color:#0f172a;">Subscription Capabilities</h3>
                            {$capabilities}

                            <h3 style="color:#0f172a;">Your License Key</h3> 

                            <p>
                                <a href="{$activationUrl}"
                                style="display:inline-block; background:#0891b2; color:#ffffff;
                                padding:12px 24px; border-radius:6px; text-decoration:none; font-weight:bold;">
                                    Activate Core-X
                                </a>
                            </p>

                            <p>
                                Keep your license key safe. You may need it for future license verification.
                            </p>

                            <p>
                                Thank you once again for choosing Core-X.
                            </p>

                            <p style="color:#64748b; font-size:13px;">
                                Powered by <strong>ALmax Cloud</strong><br>
                                Building the infrastructure for business.
                            </p>

                        </div>
                    HTML;

        $subject = 'Thank You for Choosing Core-X';

        email($user->email, $content, $subject);




        return response()->json([
            'success' => true,
            'message' => 'Activation contract and license generated. Activation email sent.',
            'data' => [
                'tx_ref' => $tx,
                'activation_url' => $activationUrl,
                'contract_id' => $record['contract']->id,
                'file_system_item_id' => $record['fileSystemItem']->id,
                'contract_file_id' => $record['contractFile']->id,
                'tx_contract_id' => $record['txContract']->id,
            ],
        ]);
    }

    private function make_hash($payload): string
    {

        $filtered_data = array_intersect_key($payload, array_flip(['amount', 'address', '_address', 'mete', 'time']));

        // Sort data to ensure consistent hash generation
        ksort($filtered_data);

        // Concatenate data into a string
        $string_data = json_encode($filtered_data);

        // Generate hash using HMAC with SHA-256
        $secret_key = env('HASH_SECRET_KEY', '095_Xy_p8_005248');
        return hash_hmac('sha256', $string_data, $secret_key);
    }

    public function services(string $namespace)
    {
        abort_unless(
            $namespace === 'com.almaxcloud.corex',
            404
        );

        $catalog = config('corex_services');

        $services = collect($catalog['applications'])
            ->merge($catalog['hardware'])
            ->map(function ($service) use ($catalog) {

                $service['price'] = array_merge([
                    'monthly' => null,
                    'yearly' => null,
                    // 'oneTime' => null,
                    'currency' => $catalog['currency'],
                ], $service['price'] ?? []);

                return $service;
            })
            ->values();

        return response()->json($services);
    }
}
