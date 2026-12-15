<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Personal state for the "Focus & future" area: which learning impulses the member has read or
     * kept, and similar lightweight preferences.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('focus_data')->nullable()->after('notification_prefs');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('focus_data');
        });
    }
};
