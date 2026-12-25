<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Days on which habits pause (ill, on holiday), what the device check found on a smart home
     * connection, and who last switched a device from the tool.
     */
    public function up(): void
    {
        Schema::create('habit_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 20);
            $table->timestamps();
            $table->index(['user_id', 'ends_on']);
        });

        Schema::table('smart_home_connections', function (Blueprint $table) {
            $table->json('device_health')->nullable();
        });

        Schema::table('smart_home_entities', function (Blueprint $table) {
            $table->timestamp('switched_at')->nullable();
            $table->foreignId('switched_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('smart_home_entities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('switched_by');
            $table->dropColumn('switched_at');
        });

        Schema::table('smart_home_connections', function (Blueprint $table) {
            $table->dropColumn('device_health');
        });

        Schema::dropIfExists('habit_breaks');
    }
};
