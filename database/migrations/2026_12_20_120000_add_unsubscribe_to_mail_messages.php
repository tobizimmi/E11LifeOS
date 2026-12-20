<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            // The raw List-Unsubscribe header (RFC 2369), encrypted like the other mail fields.
            $table->text('unsubscribe')->nullable()->after('has_attachments');
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->dropColumn('unsubscribe');
        });
    }
};
