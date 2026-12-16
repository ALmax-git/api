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
        Schema::create('xconnect_call_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('call_id')->unique();
            $table->foreignId('caller_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('mode', 16)->default('audio');
            $table->string('status', 16)->default('ringing');
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamps();
            $table->index(['caller_id', 'status', 'expires_at'], 'xconnect_call_caller_status_expiry_idx');
            $table->index(['recipient_id', 'status', 'expires_at'], 'xconnect_call_recipient_status_expiry_idx');
            $table->index('expires_at', 'xconnect_call_expiry_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('xconnect_call_sessions');
    }
};
