<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Odyssey plans are personal and keyed by user. The household link is only metadata, so deleting
     * a household must not delete the member's life designs: make household_id nullable and switch
     * the foreign key from cascade to null-on-delete.
     */
    public function up(): void
    {
        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->dropForeign(['household_id']);
        });

        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->foreignId('household_id')->nullable()->change();
        });

        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->foreign('household_id')->references('id')->on('households')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->dropForeign(['household_id']);
        });

        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->foreignId('household_id')->nullable(false)->change();
        });

        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->foreign('household_id')->references('id')->on('households')->cascadeOnDelete();
        });
    }
};
