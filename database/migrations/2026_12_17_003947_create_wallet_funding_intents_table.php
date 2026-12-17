<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_funding_intents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // The legacy wallets table has no checked-in base migration, so keep this reference indexed only.
            $table->unsignedBigInteger('wallet_id');
            $table->string('idempotency_key', 64);
            $table->string('reference', 64)->unique();
            $table->string('currency_code', 3)->default('NGN');
            $table->unsignedBigInteger('principal_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('vat_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->string('status', 32)->default('initializing');
            $table->text('authorization_url')->nullable();
            $table->string('provider_transaction_id', 32)->nullable()->unique();
            $table->unsignedBigInteger('wallet_ledger_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('transaction_id')->nullable()->unique();
            $table->string('failure_code', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('initialized_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key'], 'wallet_funding_user_idempotency_unique');
            $table->index(['wallet_id', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->foreign('wallet_ledger_transaction_id')
                ->references('id')
                ->on('wallet_ledger_transactions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (
            (Schema::hasTable('wallet_funding_intents') && DB::table('wallet_funding_intents')->exists())
            || (Schema::hasTable('wallet_ledger_transactions') && DB::table('wallet_ledger_transactions')->exists())
        ) {
            throw new RuntimeException('Wallet funding or ledger history prevents this migration from being rolled back.');
        }

        Schema::dropIfExists('wallet_funding_intents');
    }
};
