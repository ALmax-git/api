<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('x_apps', function (Blueprint $table): void {
            $table->string('account_scope', 20)->default('user');
            $table->string('feature_key', 80)->nullable();
        });

        DB::table('x_apps')->whereIn('name', [
            'com.almaxcloud.collector',
            'com.almaxcloud.realtor',
        ])->update(['account_scope' => 'client']);

        DB::table('x_apps')->where('name', 'com.almaxcloud.collector')->update([
            'feature_key' => 'collector',
        ]);

        DB::table('x_apps')->where('name', 'com.almaxcloud.realtor')->update([
            'feature_key' => 'realtor',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('x_apps', function (Blueprint $table): void {
            $table->dropColumn(['account_scope', 'feature_key']);
        });
    }
};
