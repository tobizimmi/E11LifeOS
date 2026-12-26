<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('real_estates', function (Blueprint $table) {
            // Entries for the value from the rent (App\Support\RealEstate\EarningsValue).
            $table->json('earnings_inputs')->nullable();
            // Texts, details and chosen pictures (App\Support\RealEstate\EstateExpose).
            $table->json('expose')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('real_estates', function (Blueprint $table) {
            $table->dropColumn(['earnings_inputs', 'expose']);
        });
    }
};
