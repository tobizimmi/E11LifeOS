<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            // A task is planned either roughly (an estimated duration) or exactly (a date with a
            // start and end time). Exactly-planned tasks also show up in the calendar.
            $table->unsignedSmallInteger('estimate_minutes')->nullable()->after('due_time');
            $table->string('start_time', 5)->nullable()->after('estimate_minutes');
            $table->string('end_time', 5)->nullable()->after('start_time');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn(['estimate_minutes', 'start_time', 'end_time']);
        });
    }
};
