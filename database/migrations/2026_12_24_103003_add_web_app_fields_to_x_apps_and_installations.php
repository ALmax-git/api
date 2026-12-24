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
        Schema::table('x_apps', function (Blueprint $table): void {
            $table->string('app_type', 20)->default('native');
            $table->string('launch_url', 2048)->nullable();
            $table->json('requested_permissions')->nullable();
        });

        Schema::table('x_user_installations', function (Blueprint $table): void {
            $table->json('granted_permissions')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('x_user_installations', function (Blueprint $table): void {
            $table->dropColumn('granted_permissions');
        });

        Schema::table('x_apps', function (Blueprint $table): void {
            $table->dropColumn(['app_type', 'launch_url', 'requested_permissions']);
        });
    }
};
