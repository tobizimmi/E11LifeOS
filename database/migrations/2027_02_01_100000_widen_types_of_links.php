<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links reach more areas since 1.296.0; "real_estate" does not fit into 10 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('links', function (Blueprint $table): void {
            $table->string('from_type', 30)->change();
            $table->string('to_type', 30)->change();
        });
    }

    public function down(): void
    {
        // Links to the longer names would be cut off, so the columns stay as they are.
    }
};
