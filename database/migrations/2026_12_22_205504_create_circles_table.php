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
        Schema::create('circles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('circles')->nullOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('focus', 120)->nullable();
            $table->text('summary')->nullable();
            $table->string('status', 16)->default('active');
            $table->string('visibility', 16)->default('private');
            $table->string('join_policy', 20)->default('invite_only');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['parent_id', 'status'], 'circles_parent_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('circles');
    }
};
