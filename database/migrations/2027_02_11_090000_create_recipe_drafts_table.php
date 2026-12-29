<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recipes that were imported or begun but not saved yet.
     */
    public function up(): void
    {
        Schema::create('recipe_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 500)->default('');
            $table->json('data');
            $table->string('image_path')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'household_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_drafts');
    }
};
