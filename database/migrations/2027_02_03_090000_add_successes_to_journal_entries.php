<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The success journal: five good things and what was learned (both encrypted), and whether the day
     * is complete, so that streaks are counted without reading the texts.
     */
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->text('successes')->nullable();
            $table->text('learned')->nullable();
            $table->boolean('success_done')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropColumn(['successes', 'learned', 'success_done']);
        });
    }
};
