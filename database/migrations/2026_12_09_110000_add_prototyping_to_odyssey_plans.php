<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Turns the Odyssey plan from a static form into something actionable: a "next small step"
     * (that can become a task), a reflection line ("weather report") and an optional date per
     * timeline year (so milestones can show up in the calendar).
     */
    public function up(): void
    {
        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->text('next_step')->nullable()->after('questions');
            $table->text('weather')->nullable()->after('next_step');
            $table->text('year_dates')->nullable()->after('years');
        });
    }

    public function down(): void
    {
        Schema::table('odyssey_plans', function (Blueprint $table) {
            $table->dropColumn(['next_step', 'weather', 'year_dates']);
        });
    }
};
