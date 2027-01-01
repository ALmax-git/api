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
        Schema::table('vehicles', function (Blueprint $table) {
            $table->unsignedSmallInteger('model_year')->nullable()->after('model');
            $table->string('vehicle_condition', 24)->default('good')->after('model_year');
            $table->text('condition_notes')->nullable()->after('vehicle_condition');
        });

        Schema::create('collector_vehicle_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('daily_target_minor');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'effective_from', 'effective_until'], 'collector_assignment_client_dates_idx');
            $table->index(['vehicle_id', 'effective_until'], 'collector_assignment_vehicle_active_idx');
            $table->index(['driver_id', 'effective_until'], 'collector_assignment_driver_active_idx');
        });

        Schema::create('collector_remittances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('assignment_id')->constrained('collector_vehicle_assignments')->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recorded_by_id')->constrained('users')->restrictOnDelete();
            $table->date('service_date');
            $table->unsignedBigInteger('expected_minor');
            $table->unsignedBigInteger('received_minor');
            $table->string('notes', 1000)->nullable();
            $table->json('amendments')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'service_date'], 'collector_remittance_assignment_date_unique');
            $table->index(['client_id', 'service_date'], 'collector_remittance_client_date_idx');
            $table->index(['driver_id', 'service_date'], 'collector_remittance_driver_date_idx');
            $table->index(['vehicle_id', 'service_date'], 'collector_remittance_vehicle_date_idx');
        });

        Schema::create('collector_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recorded_by_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 32);
            $table->date('expense_date');
            $table->unsignedBigInteger('amount_minor');
            $table->string('notes', 2000)->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('receipt_original_name')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'expense_date'], 'collector_expense_client_date_idx');
            $table->index(['vehicle_id', 'expense_date'], 'collector_expense_vehicle_date_idx');
            $table->index(['driver_id', 'expense_date'], 'collector_expense_driver_date_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('collector_expenses');
        Schema::dropIfExists('collector_remittances');
        Schema::dropIfExists('collector_vehicle_assignments');

        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['model_year', 'vehicle_condition', 'condition_notes']);
        });
    }
};
