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
        Schema::table('circle_memberships', function (Blueprint $table): void {
            $table->text('request_note')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('circle_memberships', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reviewed_by_id');
            $table->dropColumn(['request_note', 'review_note', 'reviewed_at']);
        });
    }
};
