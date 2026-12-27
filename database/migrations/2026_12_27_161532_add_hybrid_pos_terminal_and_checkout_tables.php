<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('pos_terminals')) {
            Schema::create('pos_terminals', function (Blueprint $table): void {
                $table->id();
                $table->string('uuid', 64)->unique();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('registered_by_id')->index();
                $table->string('name', 120);
                $table->char('token_hash', 64)->unique();
                $table->string('status', 20)->default('active')->index();
                $table->timestamp('last_seen_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_operator_sessions')) {
            Schema::create('pos_operator_sessions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('terminal_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->char('token_hash', 64)->unique();
                $table->timestamp('expires_at')->index();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('revoked_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_carts')) {
            Schema::create('pos_carts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('client_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->longText('items');
                $table->string('customer_name')->nullable();
                $table->string('customer_phone')->nullable();
                $table->string('customer_email')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('pos_carts', function (Blueprint $table): void {
            if (! Schema::hasColumn('pos_carts', 'pos_terminal_id')) {
                $table->unsignedBigInteger('pos_terminal_id')->nullable()->index();
            }
            if (! Schema::hasColumn('pos_carts', 'cashier_user_id')) {
                $table->unsignedBigInteger('cashier_user_id')->nullable()->index();
            }
            if (! Schema::hasColumn('pos_carts', 'idempotency_key')) {
                $table->string('idempotency_key', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('pos_carts', 'status')) {
                $table->string('status', 32)->default('draft')->index();
            }
            if (! Schema::hasColumn('pos_carts', 'total')) {
                $table->decimal('total', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('pos_carts', 'cash_amount')) {
                $table->decimal('cash_amount', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('pos_carts', 'transfer_amount')) {
                $table->decimal('transfer_amount', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('pos_carts', 'currency')) {
                $table->char('currency', 3)->default('NGN');
            }
            if (! Schema::hasColumn('pos_carts', 'payment_status')) {
                $table->string('payment_status', 32)->default('not_required')->index();
            }
            if (! Schema::hasColumn('pos_carts', 'payment_reference')) {
                $table->string('payment_reference', 100)->nullable()->unique();
            }
            if (! Schema::hasColumn('pos_carts', 'authorization_url')) {
                $table->text('authorization_url')->nullable();
            }
            if (! Schema::hasColumn('pos_carts', 'receipt_number')) {
                $table->string('receipt_number', 80)->nullable()->unique();
            }
            if (! Schema::hasColumn('pos_carts', 'paid_at')) {
                $table->timestamp('paid_at')->nullable();
            }
            if (! Schema::hasColumn('pos_carts', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->index();
            }
            if (! Schema::hasColumn('pos_carts', 'meta')) {
                $table->json('meta')->nullable();
            }
        });

        if (! Schema::hasTable('pos_cart_items')) {
            Schema::create('pos_cart_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('pos_cart_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('product_id')->nullable()->index();
                $table->unsignedBigInteger('variant_id')->nullable()->index();
                $table->unsignedBigInteger('stock_entry_id')->nullable()->index();
                $table->string('product_name', 255);
                $table->string('variant_label', 255)->nullable();
                $table->string('sku', 120)->nullable();
                $table->decimal('quantity', 10, 2);
                $table->decimal('unit_price', 12, 2);
                $table->decimal('line_total', 12, 2);
                $table->timestamps();
                $table->foreign('pos_cart_id')->references('id')->on('pos_carts')->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('sales') && ! Schema::hasColumn('sales', 'pos_cart_id')) {
            Schema::table('sales', function (Blueprint $table): void {
                $table->unsignedBigInteger('pos_cart_id')->nullable()->index();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'pos_cart_id')) {
            Schema::table('sales', function (Blueprint $table): void {
                $table->dropColumn('pos_cart_id');
            });
        }

        Schema::dropIfExists('pos_cart_items');

        if (Schema::hasTable('pos_carts')) {
            foreach (['idempotency_key', 'payment_reference', 'receipt_number'] as $column) {
                if (Schema::hasColumn('pos_carts', $column)) {
                    Schema::table('pos_carts', function (Blueprint $table) use ($column): void {
                        $table->dropUnique('pos_carts_'.$column.'_unique');
                    });
                }
            }

            $columns = [
                'pos_terminal_id', 'cashier_user_id', 'idempotency_key', 'status', 'total',
                'cash_amount', 'transfer_amount', 'currency', 'payment_status', 'payment_reference',
                'authorization_url', 'receipt_number', 'paid_at', 'expires_at', 'meta',
            ];
            $columns = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn('pos_carts', $column)));
            if ($columns !== []) {
                Schema::table('pos_carts', function (Blueprint $table) use ($columns): void {
                    $table->dropColumn($columns);
                });
            }
        }

        Schema::dropIfExists('pos_operator_sessions');
        Schema::dropIfExists('pos_terminals');
    }
};
