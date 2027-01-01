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
        Schema::table('file_system_mounts', function (Blueprint $table) {
            $table->string('google_account_id', 255)->nullable()->after('host_key_fingerprint');
            $table->string('google_account_email')->nullable()->after('google_account_id');
            $table->text('google_access_token')->nullable()->after('google_account_email');
            $table->text('google_refresh_token')->nullable()->after('google_access_token');
            $table->timestamp('google_token_expires_at')->nullable()->after('google_refresh_token');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('file_system_mounts', function (Blueprint $table) {
            $table->dropColumn([
                'google_account_id',
                'google_account_email',
                'google_access_token',
                'google_refresh_token',
                'google_token_expires_at',
            ]);
        });
    }
};
