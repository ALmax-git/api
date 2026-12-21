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
        Schema::table('kyc_applications', function (Blueprint $table) {
            $table->string('face_capture_path', 2048)->nullable()->after('document_back_path');
            $table->text('location_latitude')->nullable()->after('face_capture_path');
            $table->text('location_longitude')->nullable()->after('location_latitude');
            $table->text('location_accuracy_meters')->nullable()->after('location_longitude');
            $table->timestamp('location_captured_at')->nullable()->after('location_accuracy_meters');
            $table->timestamp('biometric_consent_at')->nullable()->after('location_captured_at');
            $table->timestamp('location_consent_at')->nullable()->after('biometric_consent_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kyc_applications', function (Blueprint $table) {
            $table->dropColumn([
                'face_capture_path',
                'location_latitude',
                'location_longitude',
                'location_accuracy_meters',
                'location_captured_at',
                'biometric_consent_at',
                'location_consent_at',
            ]);
        });
    }
};
