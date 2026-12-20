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
        Schema::create('x_o_auth_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('x_app_id')->unique()->constrained('x_apps')->cascadeOnDelete();
            $table->uuid('passport_client_id')->unique();
            $table->text('subject_key');
            $table->json('allowed_scopes');
            $table->text('webhook_url')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->json('webhook_events')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('x_o_auth_applications');
    }
};
