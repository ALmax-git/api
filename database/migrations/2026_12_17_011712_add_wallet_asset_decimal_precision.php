<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['assets', 'wallet_assets', 'transactions'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                throw new RuntimeException("The {$tableName} table must exist before enabling wallet operations.");
            }
        }

        $duplicateWalletAsset = DB::table('wallet_assets')
            ->select(['wallet_id', 'asset_id'])
            ->groupBy('wallet_id', 'asset_id')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicateWalletAsset !== null) {
            throw new RuntimeException('Duplicate wallet asset rows must be reconciled before this migration can run.');
        }

        // Schema::table('assets', function (Blueprint $table): void {
        //     $table->decimal('value', total: 36, places: 18)->unsigned()->default(0)->change();
        // });

        // Schema::table('wallet_assets', function (Blueprint $table): void {
        //     $table->decimal('balance', total: 36, places: 18)->unsigned()->default(0)->change();
        //     $table->decimal('locked_balance', total: 36, places: 18)->unsigned()->default(0)->change();
        //     $table->decimal('pending_balance', total: 36, places: 18)->unsigned()->default(0)->change();
        //     $table->unique(['wallet_id', 'asset_id'], 'wallet_assets_wallet_asset_unique');
        // });

        // Schema::table('transactions', function (Blueprint $table): void {
        //     $table->decimal('network_fee', total: 36, places: 18)->unsigned()->default(0)->change();
        // });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('wallet_assets') && DB::table('wallet_assets')->exists()) {
            throw new RuntimeException('Wallet asset balances use fixed precision and cannot be rolled back after wallet operations begin.');
        }

        if (Schema::hasTable('transactions') && DB::table('transactions')->exists()) {
            throw new RuntimeException('Transaction history prevents wallet precision from being rolled back.');
        }

        Schema::table('transactions', function (Blueprint $table): void {
            $table->double('network_fee')->default(0)->change();
        });

        Schema::table('wallet_assets', function (Blueprint $table): void {
            $table->dropUnique('wallet_assets_wallet_asset_unique');
            $table->double('balance')->default(0)->change();
            $table->decimal('locked_balance', total: 24, places: 8)->default(0)->change();
            $table->decimal('pending_balance', total: 24, places: 8)->default(0)->change();
        });

        Schema::table('assets', function (Blueprint $table): void {
            $table->double('value')->default(0)->change();
        });
    }
};
