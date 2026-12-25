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
        Schema::table('real_estate_invoices', function (Blueprint $table) {
            // The day of the work decides about the 15 % limit when the invoice came later.
            $table->date('work_done_on')->nullable();
            // Maintenance spread over two to five years (§ 82b EStDV).
            $table->unsignedTinyInteger('spread_years')->nullable();
            // Years an asset of its own (e.g. a fitted kitchen) is depreciated over.
            $table->unsignedTinyInteger('useful_life')->nullable();
            $table->foreignId('unit_id')->nullable()->constrained('real_estate_units')->nullOnDelete();
        });

        Schema::table('real_estates', function (Blueprint $table) {
            // How it was acquired, new building, monument, sale … ({@see TaxProfile}).
            $table->json('tax_profile')->nullable();
            // Day the property passed to the buyer; from the next one on it is no longer owned.
            $table->date('sold_on')->nullable();
        });

        Schema::table('real_estate_loans', function (Blueprint $table) {
            // Discount kept back at the payout, counts as interest.
            $table->decimal('discount', 12, 2)->nullable();
            $table->date('discount_on')->nullable();
        });

        Schema::table('real_estate_tenants', function (Blueprint $table) {
            // Usual rent of the area per month incl. utilities, to check a cheap letting (§ 21 (2) EStG).
            $table->decimal('usual_rent', 10, 2)->nullable();
            $table->boolean('is_relative')->default(false);
        });

        // Flats that were not (only) let in a year.
        Schema::create('real_estate_unit_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('real_estate_units')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('kind', 20);
            // Empty: the whole year.
            $table->unsignedTinyInteger('months')->nullable();
            $table->unsignedSmallInteger('let_days')->nullable();
            $table->unsignedSmallInteger('own_days')->nullable();
            $table->decimal('income', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['unit_id', 'year']);
        });

        // What only the owner knows about a tax year, and its figures once the return is handed in.
        Schema::create('real_estate_tax_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->json('entries')->nullable();
            $table->json('frozen')->nullable();
            $table->date('frozen_on')->nullable();
            $table->timestamps();

            $table->unique(['real_estate_id', 'year']);
        });

        // Prepayments and assessment of a member; amounts are personal.
        Schema::create('real_estate_tax_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('prepayment', 12, 2)->nullable();
            $table->decimal('prepayment_income', 12, 2)->nullable();
            $table->date('notice_on')->nullable();
            $table->decimal('notice_income', 12, 2)->nullable();
            $table->date('objection_on')->nullable();
            $table->boolean('under_review')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'household_id', 'year']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('real_estate_tax_notices');
        Schema::dropIfExists('real_estate_tax_years');
        Schema::dropIfExists('real_estate_unit_uses');
        Schema::table('real_estate_tenants', function (Blueprint $table) {
            $table->dropColumn(['usual_rent', 'is_relative']);
        });
        Schema::table('real_estate_loans', function (Blueprint $table) {
            $table->dropColumn(['discount', 'discount_on']);
        });
        Schema::table('real_estates', function (Blueprint $table) {
            $table->dropColumn(['tax_profile', 'sold_on']);
        });
        Schema::table('real_estate_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
            $table->dropColumn(['work_done_on', 'spread_years', 'useful_life']);
        });
    }
};
