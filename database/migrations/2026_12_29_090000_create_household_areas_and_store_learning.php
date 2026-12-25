<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who looks after what ("School", "Car"): new tasks with one of the words go to this person.
        Schema::create('household_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->string('icon', 16)->default('🏷️');
            $table->json('words')->nullable();
            $table->timestamps();
        });

        Schema::table('shopping_stores', function (Blueprint $table) {
            $table->boolean('learns')->default(true);
            // {"fruit>dairy": 3}: how often one section was ticked off before the other.
            $table->json('learned')->nullable();
            // {"aisles": [...], "last": "2026-…"}: the running (or last) shopping trip.
            $table->json('trip')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shopping_stores', fn (Blueprint $table) => $table->dropColumn(['learns', 'learned', 'trip']));
        Schema::dropIfExists('household_areas');
    }
};
