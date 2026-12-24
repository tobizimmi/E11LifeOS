<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a rule forwards new mails to (encrypted).
     */
    public function up(): void
    {
        Schema::table('mail_rules', function (Blueprint $table) {
            $table->text('forward_to')->nullable()->after('actions');
        });
    }

    public function down(): void
    {
        Schema::table('mail_rules', function (Blueprint $table) {
            $table->dropColumn('forward_to');
        });
    }
};
