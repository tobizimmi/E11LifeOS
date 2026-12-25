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
        Schema::table('real_estate_loans', function (Blueprint $table) {
            // The instalment as the bank charges it; empty: worked out from interest and repayment.
            $table->decimal('monthly_payment', 10, 2)->nullable();
            // After the fixed period: the expected interest and, when agreed anew, the repayment in % per year.
            $table->decimal('follow_up_rate', 5, 3)->nullable();
            $table->decimal('follow_up_repayment', 5, 3)->nullable();
            // Payee of the debits ({@see FinanceReport::payeeKey()}).
            $table->string('payment_key')->nullable();
        });

        Schema::create('real_estate_loan_extras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('real_estate_loans')->cascadeOnDelete();
            $table->date('paid_on');
            $table->decimal('amount', 12, 2);
            // Again every year, until the last date when there is one.
            $table->boolean('yearly')->default(false);
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        // What the bank statement says about a month; the plan goes on from there.
        Schema::create('real_estate_loan_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('real_estate_loans')->cascadeOnDelete();
            $table->date('month');
            $table->decimal('interest', 10, 2)->nullable();
            $table->decimal('principal', 12, 2)->nullable();
            $table->decimal('balance', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['loan_id', 'month']);
        });

        Schema::create('real_estate_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // Interest after the fixed period; empty: what each loan has.
            $table->decimal('follow_up_rate', 5, 2)->nullable();
            $table->decimal('vacancy_rate', 5, 2);
            $table->decimal('rent_increase', 5, 2);
            $table->decimal('cost_increase', 5, 2);
            $table->decimal('value_increase', 5, 2);
            $table->decimal('upkeep_per_sqm', 6, 2);
            $table->timestamps();

            $table->unique(['real_estate_id', 'name']);
        });

        Schema::table('real_estates', function (Blueprint $table) {
            // Interest of savings, to compare with an extra repayment.
            $table->decimal('savings_rate', 5, 2)->nullable();
            // Money set aside for the property, the start of the liquidity plan.
            $table->decimal('liquid_funds', 12, 2)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('real_estates', function (Blueprint $table) {
            $table->dropColumn(['savings_rate', 'liquid_funds']);
        });
        Schema::dropIfExists('real_estate_scenarios');
        Schema::dropIfExists('real_estate_loan_months');
        Schema::dropIfExists('real_estate_loan_extras');
        Schema::table('real_estate_loans', function (Blueprint $table) {
            $table->dropColumn(['monthly_payment', 'follow_up_rate', 'follow_up_repayment', 'payment_key']);
        });
    }
};
