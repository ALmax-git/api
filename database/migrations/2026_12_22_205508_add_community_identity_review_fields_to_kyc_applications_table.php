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
        Schema::table('kyc_applications', function (Blueprint $table): void {
            $table->timestamp('identity_document_verified_at')->nullable()->after('location_consent_at');
            $table->foreignId('identity_document_verified_by_id')->nullable()->after('identity_document_verified_at')->constrained('users')->nullOnDelete();
            $table->timestamp('in_person_face_verified_at')->nullable()->after('identity_document_verified_by_id');
            $table->foreignId('in_person_face_verified_by_id')->nullable()->after('in_person_face_verified_at')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kyc_applications', function (Blueprint $table): void {
            $table->dropForeign(['in_person_face_verified_by_id']);
            $table->dropForeign(['identity_document_verified_by_id']);
            $table->dropColumn([
                'identity_document_verified_at',
                'identity_document_verified_by_id',
                'in_person_face_verified_at',
                'in_person_face_verified_by_id',
            ]);
        });
    }
};
