<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Local comparative rent per m², entered once per property.
        Schema::table('real_estates', function (Blueprint $table) {
            $table->decimal('local_rent', 6, 2)->nullable();
        });
        // Entries for the stress test (App\Support\RealEstate\StressTest).
        Schema::table('users', function (Blueprint $table) {
            $table->json('estate_stress')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('real_estates', fn (Blueprint $table) => $table->dropColumn('local_rent'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('estate_stress'));
    }
};
