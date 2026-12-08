<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Odyssey plan from "Designing Your Life": three different five-year life designs
     * (the obvious path, the alternative, the wildcard) with a timeline, open questions and the
     * four gauges (resources, liking, confidence, coherence). Personal – only the member sees them.
     */
    public function up(): void
    {
        Schema::create('odyssey_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('variant', 20);
            $table->string('title')->nullable();
            $table->text('summary')->nullable();
            $table->text('years')->nullable();
            $table->text('questions')->nullable();
            $table->text('gauges')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'variant']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odyssey_plans');
    }
};
