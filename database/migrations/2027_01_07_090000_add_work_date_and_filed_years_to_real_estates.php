<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The 15 % limit goes by the day of the work, not by the date of the invoice.
        Schema::table('real_estate_invoices', fn (Blueprint $table) => $table->date('work_done_on')->nullable());

        // A kitchen bought with the property is taken out of the price of the building.
        Schema::table('real_estate_assets', fn (Blueprint $table) => $table->boolean('in_purchase_price')->default(false));

        // The figures as they were handed in, to notice later changes.
        Schema::table('real_estate_tax_years', function (Blueprint $table) {
            $table->json('filed')->nullable();
            $table->date('filed_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('real_estate_tax_years', fn (Blueprint $table) => $table->dropColumn(['filed', 'filed_on']));
        Schema::table('real_estate_assets', fn (Blueprint $table) => $table->dropColumn('in_purchase_price'));
        Schema::table('real_estate_invoices', fn (Blueprint $table) => $table->dropColumn('work_done_on'));
    }
};
