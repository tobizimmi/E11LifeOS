<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('real_estates', function (Blueprint $table) {
            // Inherited, gifted, sold, expert's report (App\Support\RealEstate\TaxCase).
            $table->json('tax_case')->nullable();
        });
        Schema::table('real_estate_loans', function (Blueprint $table) {
            // Part of the loan the bank keeps at the payout.
            $table->decimal('disagio', 12, 2)->nullable();
        });
        Schema::table('real_estate_tax_years', function (Blueprint $table) {
            // Figures of another tax program, by line of Anlage V.
            $table->json('compared')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            // Rental income the tax office has assumed for the prepayments.
            $table->json('estate_prepayment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('real_estates', fn (Blueprint $table) => $table->dropColumn('tax_case'));
        Schema::table('real_estate_loans', fn (Blueprint $table) => $table->dropColumn('disagio'));
        Schema::table('real_estate_tax_years', fn (Blueprint $table) => $table->dropColumn('compared'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('estate_prepayment'));
    }
};
