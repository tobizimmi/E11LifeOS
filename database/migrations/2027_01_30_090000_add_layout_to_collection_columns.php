<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Width and line breaks of a column in the table.
        Schema::table('collection_properties', fn (Blueprint $table) => $table->json('layout')->nullable());
        // Which entries get a colour, see App\Support\Collections\ColorRules.
        Schema::table('collections', fn (Blueprint $table) => $table->json('color_rules')->nullable());
    }

    public function down(): void
    {
        Schema::table('collection_properties', fn (Blueprint $table) => $table->dropColumn('layout'));
        Schema::table('collections', fn (Blueprint $table) => $table->dropColumn('color_rules'));
    }
};
