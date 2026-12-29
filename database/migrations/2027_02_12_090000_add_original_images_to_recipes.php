<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The photos or the PDF a recipe was read from, to look things up when something is missing.
     */
    public function up(): void
    {
        foreach (['recipes', 'recipe_drafts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('original_images')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['recipes', 'recipe_drafts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('original_images');
            });
        }
    }
};
