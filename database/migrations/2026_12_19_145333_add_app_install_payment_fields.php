<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
        Schema::table('x_apps', function (Blueprint $table): void {
            $table->unsignedBigInteger('install_price_minor')->default(0)->after('requires_consent');
        });

        Schema::table('x_user_installations', function (Blueprint $table): void {
            $table->unsignedBigInteger('purchase_amount_minor')->nullable()->after('uninstalled_at');
            $table->foreignId('purchase_transaction_id')
                ->nullable()
                ->after('purchase_amount_minor')
                ->constrained('transactions')
                ->restrictOnDelete();
            $table->foreignId('purchase_ledger_transaction_id')
                ->nullable()
                ->after('purchase_transaction_id')
                ->constrained('wallet_ledger_transactions')
                ->restrictOnDelete();
            $table->timestamp('purchased_at')->nullable()->after('purchase_ledger_transaction_id');
            $table->boolean('is_grandfathered')->default(false)->after('purchased_at');
        });

        DB::table('x_user_installations')
            ->whereIn('x_app_id', function (QueryBuilder $query): void {
                $query->select('id')
                    ->from('x_apps')
                    ->whereIn('name', [
                        'com.almaxcloud.xdev',
                        'com.almaxcloud.xconnect',
                        'com.almaxcloud.terminal',
                    ]);
            })
            ->update(['is_grandfathered' => true]);

        DB::table('x_apps')->where('is_system', true)->where('name', 'com.almaxcloud.xdev')->update([
            'install_price_minor' => 50_000,
        ]);
        DB::table('x_apps')->where('is_system', true)->where('name', 'com.almaxcloud.xconnect')->update([
            'install_price_minor' => 75_000,
        ]);
        DB::table('x_apps')->where('is_system', true)->where('name', 'com.almaxcloud.terminal')->update([
            'install_price_minor' => 150_000,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('x_user_installations')
            ->whereNotNull('purchase_transaction_id')
            ->orWhereNotNull('purchase_ledger_transaction_id')
            ->exists()) {
            throw new RuntimeException('App installation purchase history cannot be rolled back.');
        }

        Schema::table('x_user_installations', function (Blueprint $table): void {
            $table->dropForeign(['purchase_transaction_id']);
            $table->dropForeign(['purchase_ledger_transaction_id']);
            $table->dropColumn([
                'purchase_amount_minor',
                'purchase_transaction_id',
                'purchase_ledger_transaction_id',
                'purchased_at',
                'is_grandfathered',
            ]);
        });

        Schema::table('x_apps', function (Blueprint $table): void {
            $table->dropColumn('install_price_minor');
        });
    }
};
