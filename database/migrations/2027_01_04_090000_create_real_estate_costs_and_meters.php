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
        // Costs that come back every month, quarter or year (property tax, insurance, management …).
        Schema::create('real_estate_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 30);
            $table->string('label');
            $table->decimal('amount', 12, 2);
            $table->string('frequency', 20)->default('yearly');
            // First payment; without one the cost has been there since the purchase.
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // The tenants pay it through the utility statement, from this day on (empty = always).
            $table->boolean('recoverable')->default(false);
            $table->date('recoverable_from')->nullable();
            // Decided what happens with it once the property is let.
            $table->date('checked_on')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('real_estate_repairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('real_estate_units')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('real_estate_invoices')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('reported');
            $table->date('reported_on');
            $table->date('done_on')->nullable();
            $table->string('contractor')->nullable();
            $table->timestamps();
        });

        // Regular checks and services with their next date.
        Schema::create('real_estate_maintenances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('real_estate_units')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->unsignedSmallInteger('interval_months')->default(12);
            $table->date('due_on');
            $table->string('contractor')->nullable();
            $table->string('notes', 1000)->nullable();
            // The days it was done, newest first: proof for the insurance and the tenants.
            $table->json('done_dates')->nullable();
            $table->timestamps();
        });

        Schema::table('real_estate_invoices', function (Blueprint $table) {
            // "repair" or "maintenance": counts for the tax, but not in the budget of purchase and renovation.
            $table->string('upkeep', 20)->nullable();
            $table->foreignId('maintenance_id')->nullable()->constrained('real_estate_maintenances')->nullOnDelete();
        });

        Schema::create('real_estate_meters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            // Without a flat it measures the whole house.
            $table->foreignId('unit_id')->nullable()->constrained('real_estate_units')->nullOnDelete();
            $table->string('kind', 20);
            $table->string('name', 100);
            $table->string('number', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('real_estate_meter_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meter_id')->constrained('real_estate_meters')->cascadeOnDelete();
            $table->date('read_on');
            $table->decimal('value', 14, 3);
            $table->timestamps();

            $table->unique(['meter_id', 'read_on']);
        });

        Schema::table('real_estate_utility_statements', function (Blueprint $table) {
            // CO₂ costs of the heating and what decides the landlord's share (CO2KostAufG).
            $table->json('co2')->nullable();
            // The result as it was sent; later changes of readings or rents do not alter it.
            $table->json('sent_result')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('real_estate_utility_statements', function (Blueprint $table) {
            $table->dropColumn(['co2', 'sent_result']);
        });
        Schema::dropIfExists('real_estate_meter_readings');
        Schema::dropIfExists('real_estate_meters');
        Schema::table('real_estate_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('maintenance_id');
            $table->dropColumn('upkeep');
        });
        Schema::dropIfExists('real_estate_maintenances');
        Schema::dropIfExists('real_estate_repairs');
        Schema::dropIfExists('real_estate_costs');
    }
};
