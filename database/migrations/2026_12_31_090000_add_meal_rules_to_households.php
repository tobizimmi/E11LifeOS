<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fixed patterns of the meal plan, e.g. "pizza on Fridays" or "vegetarian twice a week".
     */
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->json('meal_rules')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->dropColumn('meal_rules');
        });
    }
};
