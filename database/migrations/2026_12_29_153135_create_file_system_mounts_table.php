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
        Schema::create('file_system_mounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('provider', 20);
            $table->text('endpoint')->nullable();
            $table->string('host', 255)->nullable();
            $table->unsignedSmallInteger('port')->default(22);
            $table->string('remote_path', 2048)->default('/');
            $table->string('username')->nullable();
            $table->text('password')->nullable();
            $table->text('private_key')->nullable();
            $table->text('public_key')->nullable();
            $table->text('passphrase')->nullable();
            $table->string('host_key_fingerprint', 128)->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'name']);
            $table->index(['user_id', 'provider']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('file_system_mounts');
    }
};
