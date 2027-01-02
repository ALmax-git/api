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
        Schema::create('storefront_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 64)->unique();
            $table->unsignedBigInteger('domain_id')->nullable()->index();
            $table->unsignedBigInteger('client_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('idempotency_key', 80)->unique();
            $table->string('customer_name', 160);
            $table->string('customer_email', 190);
            $table->string('customer_phone', 40);
            $table->decimal('total', 12, 2);
            $table->char('currency', 3)->default('NGN');
            $table->string('status', 32)->default('awaiting_payment')->index();
            $table->string('payment_reference', 100)->unique();
            $table->text('authorization_url')->nullable();
            $table->unsignedBigInteger('provider_fee_minor')->default(0);
            $table->unsignedBigInteger('wallet_credit_minor')->default(0);
            $table->string('origin', 255);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('storefront_orders');
    }
};
