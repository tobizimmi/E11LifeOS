<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_lists', function (Blueprint $table) {
            $table->boolean('to_pantry')->default(false);
        });

        // What ticking off put into the pantry, so a slip can be taken back exactly.
        Schema::table('shopping_list_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('pantry_item_id')->nullable();
            $table->decimal('pantry_added', 12, 3)->nullable();
            $table->boolean('pantry_new')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('shopping_lists', fn (Blueprint $table) => $table->dropColumn('to_pantry'));
        Schema::table('shopping_list_entries', fn (Blueprint $table) => $table->dropColumn(['pantry_item_id', 'pantry_added', 'pantry_new']));
    }
};
