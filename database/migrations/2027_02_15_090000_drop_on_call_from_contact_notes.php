<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The call screen shows how many points are open, no longer single ones chosen for it.
     */
    public function up(): void
    {
        Schema::table('contact_notes', fn (Blueprint $table) => $table->dropColumn('on_call'));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contact_notes', fn (Blueprint $table) => $table->boolean('on_call')->default(false)->after('pinned'));
    }
};
