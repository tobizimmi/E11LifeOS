<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Personal reflection tools of the "Focus & future" area: "Aufreger & reframing" entries and
     * ABC lists. Private to the member who created them.
     */
    public function up(): void
    {
        Schema::create('reflection_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title')->nullable();
            $table->json('data')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reflection_entries');
    }
};
