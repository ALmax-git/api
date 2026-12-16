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
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'sku')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->string('sku', 64)->nullable()->unique();
            });

            DB::table('products')
                ->whereNull('sku')
                ->update(['sku' => DB::raw("CONCAT('CX-P-', COALESCE(client_id, 0), '-', id)")]);
        }

        if (Schema::hasTable('product_variants') && ! Schema::hasColumn('product_variants', 'sku')) {
            Schema::table('product_variants', function (Blueprint $table): void {
                $table->string('sku', 64)->nullable()->unique();
            });

            DB::table('product_variants')
                ->whereNull('sku')
                ->update(['sku' => DB::raw("CONCAT('CX-V-', id)")]);
        }

        if (Schema::hasTable('product_variants')) {
            $soldUniqueIndex = collect(Schema::getIndexes('product_variants'))->first(
                fn (array $index): bool => $index['unique'] && $index['columns'] === ['sold'],
            );

            if ($soldUniqueIndex) {
                Schema::table('product_variants', function (Blueprint $table) use ($soldUniqueIndex): void {
                    $table->dropUnique($soldUniqueIndex['name']);
                });
            }
        }

        if (Schema::hasTable('stock_entries') && ! Schema::hasColumn('stock_entries', 'movement_type')) {
            Schema::table('stock_entries', function (Blueprint $table): void {
                $table->string('movement_type', 20)->default('legacy')->index();
            });
        }

        if (Schema::hasTable('journal_entries') && ! Schema::hasColumn('journal_entries', 'meta')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->json('meta')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('journal_entries') && Schema::hasColumn('journal_entries', 'meta')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->dropColumn('meta');
            });
        }

        if (Schema::hasTable('stock_entries') && Schema::hasColumn('stock_entries', 'movement_type')) {
            Schema::table('stock_entries', function (Blueprint $table): void {
                $table->dropIndex(['movement_type']);
                $table->dropColumn('movement_type');
            });
        }

        if (Schema::hasTable('product_variants') && Schema::hasColumn('product_variants', 'sku')) {
            Schema::table('product_variants', function (Blueprint $table): void {
                $table->dropUnique(['sku']);
                $table->dropColumn('sku');
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'sku')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropUnique(['sku']);
                $table->dropColumn('sku');
            });
        }
    }
};
