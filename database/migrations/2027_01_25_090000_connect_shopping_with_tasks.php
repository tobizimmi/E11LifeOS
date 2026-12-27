<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A task can stand for going shopping with a list (App\Support\Shopping\ShoppingTrip), and the
     * household remembers products it named itself after scanning them (App\Support\ProductLookup).
     */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('shopping_list_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('household_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('barcode', 14);
            $table->string('name');
            $table->string('quantity')->nullable();
            $table->timestamps();
            $table->unique(['household_id', 'barcode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_products');
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shopping_list_id');
        });
    }
};
