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
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('circle_id')->nullable()->after('client_id')->constrained('circles')->nullOnDelete();
            $table->index(['circle_id', 'id'], 'messages_circle_id_id_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropForeign(['circle_id']);
            $table->dropIndex('messages_circle_id_id_idx');
            $table->dropColumn('circle_id');
        });
    }
};
