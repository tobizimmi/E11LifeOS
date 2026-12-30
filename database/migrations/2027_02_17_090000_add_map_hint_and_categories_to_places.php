<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A short hint, the position on the map and categories of the household's own.
     */
    public function up(): void
    {
        Schema::table('places', function (Blueprint $table) {
            $table->string('hint', 120)->nullable()->after('cuisine');
            $table->decimal('latitude', 10, 7)->nullable()->after('city');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->timestamp('located_at')->nullable()->after('longitude');
        });

        Schema::table('households', fn (Blueprint $table) => $table->boolean('places_map')->default(false));

        Schema::create('place_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('icon', 16)->nullable();
            $table->timestamps();

            $table->unique(['household_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_categories');
        Schema::table('households', fn (Blueprint $table) => $table->dropColumn('places_map'));
        Schema::table('places', fn (Blueprint $table) => $table->dropColumn(['hint', 'latitude', 'longitude', 'located_at']));
    }
};
