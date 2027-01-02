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
            $table->string('access_permission', 100)->nullable();
        });

        DB::table('x_apps')->where('name', 'com.almaxcloud.collector')->update([
            'access_permission' => 'collector_access',
        ]);

        DB::table('x_apps')->where('name', 'com.almaxcloud.realtor')->update([
            'access_permission' => 'realtor_access',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('x_apps', function (Blueprint $table): void {
            $table->dropColumn('access_permission');
        });
    }
};
