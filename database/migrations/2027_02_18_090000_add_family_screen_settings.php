<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the family screen shows, and the photos behind it.
     */
    public function up(): void
    {
        Schema::table('households', fn (Blueprint $table) => $table->json('kiosk')->nullable());

        Schema::create('kiosk_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('path');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_images');
        Schema::table('households', fn (Blueprint $table) => $table->dropColumn('kiosk'));
    }
};
