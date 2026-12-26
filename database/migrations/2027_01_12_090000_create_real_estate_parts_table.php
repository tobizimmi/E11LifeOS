<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Parts of a building that wear out: roof, heating, windows …
        Schema::create('real_estate_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedSmallInteger('built_year');
            $table->unsignedTinyInteger('lifetime');
            $table->decimal('cost', 12, 2)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });
        Schema::table('real_estate_tenants', function (Blueprint $table) {
            // Part of the cold rent for a garage or parking space (own line in the tax return).
            $table->decimal('garage_rent', 10, 2)->nullable();
            // Where the deposit lies.
            $table->string('deposit_account', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_parts');
        Schema::table('real_estate_tenants', fn (Blueprint $table) => $table->dropColumn(['garage_rent', 'deposit_account']));
    }
};
