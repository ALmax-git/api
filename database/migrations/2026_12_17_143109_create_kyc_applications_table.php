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
        Schema::create('kyc_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('legal_name');
            $table->text('date_of_birth');
            $table->text('address');
            $table->string('document_type', 32);
            $table->text('document_number');
            $table->string('document_front_path', 2048);
            $table->string('document_back_path', 2048)->nullable();
            $table->string('status', 24)->default('pending');
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // This rollback deletes KYC audit records; production rollbacks require an explicit retention decision.
        Schema::dropIfExists('kyc_applications');
    }
};
