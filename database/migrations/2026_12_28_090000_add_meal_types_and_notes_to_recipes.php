<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            // Meals the recipe suits, e.g. ["lunch","dinner"] or ["side"]; null = read from title and categories.
            $table->json('meal_types')->nullable();
        });

        Schema::table('meal_plan_preferences', function (Blueprint $table) {
            $table->boolean('use_cookbook')->default(true);
        });

        // Notes only their author sees.
        Schema::create('recipe_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['recipe_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_notes');
        Schema::table('meal_plan_preferences', fn (Blueprint $table) => $table->dropColumn('use_cookbook'));
        Schema::table('recipes', fn (Blueprint $table) => $table->dropColumn('meal_types'));
    }
};
