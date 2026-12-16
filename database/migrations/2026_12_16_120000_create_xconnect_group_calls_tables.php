<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('xconnect_group_calls', function (Blueprint $table): void {
            $table->id();
            $table->uuid('call_id')->unique();
            $table->foreignId('creator_id')->constrained('users')->cascadeOnDelete();
            $table->string('mode', 16)->default('audio');
            $table->string('status', 16)->default('ringing');
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamps();
            $table->index(['status', 'expires_at'], 'xconnect_group_status_expiry_idx');
        });

        Schema::create('xconnect_group_call_participants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_call_id')->constrained('xconnect_group_calls')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->default('invited');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->unique(['group_call_id', 'user_id'], 'xconnect_group_participant_unique');
            $table->index(['user_id', 'status'], 'xconnect_group_user_status_idx');
            $table->index(['group_call_id', 'status'], 'xconnect_group_call_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('xconnect_group_call_participants');
        Schema::dropIfExists('xconnect_group_calls');
    }
};
