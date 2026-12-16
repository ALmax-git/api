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
        if (! Schema::hasTable('xconnect_presence_sessions')) {
            Schema::create('xconnect_presence_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('device_id', 64);
                $table->string('network_mode', 16)->default('main');
                $table->unsignedBigInteger('client_id')->nullable();
                $table->timestamp('last_seen_at')->useCurrent();
                $table->timestamp('expires_at')->useCurrent();
                $table->timestamps();
                $table->unique(['user_id', 'device_id']);
                $table->index(['user_id', 'expires_at']);
            });
        }

        if (! Schema::hasIndex('xconnect_presence_sessions', 'xconnect_presence_mode_client_expires_idx')) {
            Schema::table('xconnect_presence_sessions', function (Blueprint $table): void {
                $table->index(
                    ['network_mode', 'client_id', 'expires_at'],
                    'xconnect_presence_mode_client_expires_idx',
                );
            });
        }

        if (! Schema::hasIndex('xconnect_presence_sessions', 'xconnect_presence_expires_idx')) {
            Schema::table('xconnect_presence_sessions', function (Blueprint $table): void {
                $table->index('expires_at', 'xconnect_presence_expires_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('xconnect_presence_sessions');
    }
};
