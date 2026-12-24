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
        Schema::create('financings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 24);
            $table->string('name');
            $table->string('lender')->nullable();
            $table->string('contract_number')->nullable();
            // Loan amount; for leasing the list price of the object (information only).
            $table->decimal('amount', 14, 2)->default(0);
            $table->decimal('down_payment', 14, 2)->default(0);
            $table->decimal('interest_rate', 6, 3)->nullable();
            $table->decimal('monthly_rate', 12, 2)->default(0);
            // Final (balloon) instalment of a loan or the purchase option of a leasing contract.
            $table->decimal('final_payment', 14, 2)->default(0);
            $table->date('starts_on');
            $table->unsignedSmallInteger('term_months')->nullable();
            // Remaining debt as stated by the bank; the calculation goes on from there.
            $table->decimal('balance', 14, 2)->nullable();
            $table->date('balance_on')->nullable();
            $table->json('extra_payments')->nullable();
            $table->unsignedInteger('km_per_year')->nullable();
            $table->unsignedInteger('km_start')->nullable();
            $table->decimal('km_extra_cost', 8, 4)->nullable();
            $table->date('cancel_by')->nullable();
            $table->unsignedSmallInteger('remind_days')->default(60);
            $table->string('payment_key')->nullable();
            $table->date('closed_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'closed_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('financings');
    }
};
