<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_connections', function (Blueprint $table) {
            $table->json('export_sources')->nullable()->after('cached_events');
        });

        Schema::create('calendar_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_connection_id')->constrained()->cascadeOnDelete();
            // "task:12" or source and fingerprint of any other date.
            $table->string('key', 100);
            $table->string('event_id', 64);
            $table->date('date');
            $table->string('time', 5)->nullable();
            $table->string('hash', 64);
            // Deleted by the member in the other calendar: stays away until the entry changes.
            $table->boolean('dismissed')->default(false);
            $table->timestamps();

            $table->unique(['calendar_connection_id', 'key']);
            $table->unique(['calendar_connection_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_exports');
        Schema::table('calendar_connections', function (Blueprint $table) {
            $table->dropColumn('export_sources');
        });
    }
};
