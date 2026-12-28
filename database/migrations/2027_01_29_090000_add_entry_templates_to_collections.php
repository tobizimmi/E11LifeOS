<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What new entries of the collection can start from, see App\Support\Collections\EntryCopies.
        Schema::table('collections', fn (Blueprint $table) => $table->json('entry_templates')->nullable());
    }

    public function down(): void
    {
        Schema::table('collections', fn (Blueprint $table) => $table->dropColumn('entry_templates'));
    }
};
