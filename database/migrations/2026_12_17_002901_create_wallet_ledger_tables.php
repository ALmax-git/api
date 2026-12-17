<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_ledger_assets', function (Blueprint $table): void {
            $table->string('asset_code', 12)->primary();
            $table->string('name', 64);
            $table->unsignedTinyInteger('asset_scale');
            $table->unsignedBigInteger('reference_value_minor')->nullable();
            $table->string('reference_currency_code', 12)->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->boolean('transfer_enabled')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('reference_currency_code')
                ->references('asset_code')
                ->on('wallet_ledger_assets')
                ->restrictOnDelete();
        });

        Schema::create('wallet_ledger_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('account_code', 100)->unique();
            $table->unsignedBigInteger('wallet_id')->nullable()->index();
            $table->string('account_type', 32);
            $table->string('normal_balance', 6)->default('credit');
            $table->string('asset_code', 12);
            $table->bigInteger('balance_minor')->default(0);
            $table->boolean('allow_negative_balance')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('asset_code')
                ->references('asset_code')
                ->on('wallet_ledger_assets')
                ->restrictOnDelete();
            $table->unique(['wallet_id', 'asset_code']);
        });

        Schema::create('wallet_ledger_transactions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('source', 64);
            $table->string('idempotency_key', 128);
            $table->char('payload_hash', 64);
            $table->string('asset_code', 12);
            $table->string('transaction_type', 64);
            $table->string('description')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->foreign('asset_code')
                ->references('asset_code')
                ->on('wallet_ledger_assets')
                ->restrictOnDelete();
            $table->unique(['source', 'idempotency_key']);
            $table->index(['asset_code', 'posted_at']);
        });

        Schema::create('wallet_ledger_postings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wallet_ledger_transaction_id')
                ->constrained('wallet_ledger_transactions')
                ->restrictOnDelete();
            $table->foreignId('wallet_ledger_account_id')
                ->constrained('wallet_ledger_accounts')
                ->restrictOnDelete();
            $table->string('side', 6);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('created_at')->useCurrent();

            $table->unique([
                'wallet_ledger_transaction_id',
                'wallet_ledger_account_id',
                'side',
            ], 'wallet_ledger_postings_tx_account_side_unique');
            $table->index(['wallet_ledger_account_id', 'id']);
        });

        DB::table('wallet_ledger_assets')->insert([
            [
                'asset_code' => 'NGN',
                'name' => 'Nigerian Naira',
                'asset_scale' => 2,
                'reference_value_minor' => null,
                'reference_currency_code' => null,
                'is_enabled' => true,
                'transfer_enabled' => true,
                'metadata' => json_encode(['kind' => 'fiat']),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'asset_code' => 'FADA',
                'name' => 'Core-X FADA',
                'asset_scale' => 6,
                'reference_value_minor' => null,
                'reference_currency_code' => null,
                'is_enabled' => true,
                'transfer_enabled' => false,
                'metadata' => json_encode(['kind' => 'corex_asset']),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        if (
            (Schema::hasTable('wallet_ledger_postings') && DB::table('wallet_ledger_postings')->exists())
            || (Schema::hasTable('wallet_ledger_transactions') && DB::table('wallet_ledger_transactions')->exists())
            || (Schema::hasTable('wallet_ledger_accounts') && DB::table('wallet_ledger_accounts')->where('balance_minor', '!=', 0)->exists())
        ) {
            throw new RuntimeException('Wallet ledger history prevents this migration from being rolled back.');
        }

        Schema::dropIfExists('wallet_ledger_postings');
        Schema::dropIfExists('wallet_ledger_transactions');
        Schema::dropIfExists('wallet_ledger_accounts');
        Schema::dropIfExists('wallet_ledger_assets');
    }
};
