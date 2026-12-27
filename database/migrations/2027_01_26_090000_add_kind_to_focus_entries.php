<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Building blocks of a day that are no tasks (App\Support\Today\DayPlan): cooking, a habit, a way.
     */
    public function up(): void
    {
        Schema::table('focus_entries', function (Blueprint $table) {
            $table->string('kind', 10)->nullable();
            // The meal or habit it stands for.
            $table->unsignedBigInteger('ref_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('focus_entries', function (Blueprint $table) {
            $table->dropColumn(['kind', 'ref_id']);
        });
    }
};
