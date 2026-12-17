<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_transfer_intents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('recipient_wallet_id');
            $table->unsignedBigInteger('asset_id');
            $table->string('idempotency_key', 64);
            $table->string('reference', 64)->unique();
            $table->unsignedBigInteger('principal_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('vat_minor');
            $table->unsignedBigInteger('total_minor');
            $table->string('status', 24)->default('succeeded');
            $table->unsignedBigInteger('wallet_ledger_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('transaction_id')->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key'], 'wallet_transfer_user_idempotency_unique');
            $table->index(['wallet_id', 'created_at']);
            $table->index(['recipient_wallet_id', 'created_at']);
            $table->foreign('wallet_ledger_transaction_id')
                ->references('id')
                ->on('wallet_ledger_transactions')
                ->restrictOnDelete();
        });

        Schema::create('fada_airdrop_pools', function (Blueprint $table): void {
            $table->id();
            $table->string('pool_code', 64)->unique();
            $table->unsignedBigInteger('cap_units');
            $table->unsignedBigInteger('distributed_units')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('fada_airdrop_pools')->insert([
            'id' => 1,
            'pool_code' => 'fada-community-30-percent',
            'cap_units' => 300_000_000_000,
            'distributed_units' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('fada_airdrop_claims', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('pool_id')->constrained('fada_airdrop_pools')->restrictOnDelete();
            $table->unsignedBigInteger('wallet_id');
            $table->date('claim_date');
            $table->unsignedSmallInteger('streak_days')->default(1);
            $table->unsignedBigInteger('amount_units')->default(0);
            $table->string('idempotency_key', 64);
            $table->string('reference', 64)->unique();
            $table->string('status', 24)->default('checked_in');
            $table->unsignedBigInteger('wallet_ledger_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('transaction_id')->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'claim_date'], 'fada_airdrop_user_date_unique');
            $table->unique(['user_id', 'idempotency_key'], 'fada_airdrop_user_idempotency_unique');
            $table->index(['claim_date', 'amount_units']);
            $table->foreign('wallet_ledger_transaction_id')
                ->references('id')
                ->on('wallet_ledger_transactions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (
            (Schema::hasTable('fada_airdrop_claims') && DB::table('fada_airdrop_claims')->exists())
            || (Schema::hasTable('wallet_transfer_intents') && DB::table('wallet_transfer_intents')->exists())
            || (Schema::hasTable('fada_airdrop_pools') && DB::table('fada_airdrop_pools')->where('distributed_units', '>', 0)->exists())
        ) {
            throw new RuntimeException('Wallet transfer and FADA airdrop history cannot be rolled back.');
        }

        Schema::dropIfExists('fada_airdrop_claims');
        Schema::dropIfExists('fada_airdrop_pools');
        Schema::dropIfExists('wallet_transfer_intents');
    }
};
