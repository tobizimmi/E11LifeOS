<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A packing item can need more than one of a thing (e.g. several T-shirts). The target count
     * is scaled to the length of the trip when a template is applied; packed_count tracks how many
     * are already in the bag.
     */
    public function up(): void
    {
        Schema::table('trip_packing_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('quantity')->default(1)->after('category');
            $table->unsignedSmallInteger('packed_count')->default(0)->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('trip_packing_items', function (Blueprint $table) {
            $table->dropColumn(['quantity', 'packed_count']);
        });
    }
};
