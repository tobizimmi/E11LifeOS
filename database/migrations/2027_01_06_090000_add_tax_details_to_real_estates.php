<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('real_estates', function (Blueprint $table) {
            // linear (by year of construction), degressive (new homes) or own (shorter life by an expert's report).
            $table->string('depreciation_method', 20)->default('linear');
            $table->decimal('depreciation_rate', 5, 2)->nullable();
            // Costs eligible for the special depreciation of new rental homes (§ 7b EStG).
            $table->decimal('special_depreciation_base', 12, 2)->nullable();
        });

        Schema::table('real_estate_invoices', function (Blueprint $table) {
            // Without VAT, when it is not 19 %; decides about the 15 % limit.
            $table->decimal('net_amount', 12, 2)->nullable();
            // Larger maintenance spread over two to five years (§ 82b EStDV).
            $table->unsignedTinyInteger('spread_years')->nullable();
        });

        // Things depreciated on their own: a kitchen, furniture, the work on a monument.
        Schema::create('real_estate_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('real_estate_invoices')->nullOnDelete();
            $table->string('kind', 20)->default('item');
            $table->string('label');
            $table->date('acquired_on');
            $table->decimal('cost', 12, 2);
            $table->unsignedTinyInteger('useful_years')->default(10);
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        // What only the owner knows about a year: garages, grants, costs of the loan, trips …
        Schema::create('real_estate_tax_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->json('entries')->nullable();
            $table->timestamps();

            $table->unique(['real_estate_id', 'year']);
        });

        Schema::table('tax_returns', function (Blueprint $table) {
            // The figures of the tax office's notice (encrypted).
            $table->text('assessment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tax_returns', fn (Blueprint $table) => $table->dropColumn('assessment'));
        Schema::dropIfExists('real_estate_tax_years');
        Schema::dropIfExists('real_estate_assets');
        Schema::table('real_estate_invoices', fn (Blueprint $table) => $table->dropColumn(['net_amount', 'spread_years']));
        Schema::table('real_estates', fn (Blueprint $table) => $table->dropColumn(['depreciation_method', 'depreciation_rate', 'special_depreciation_base']));
    }
};
