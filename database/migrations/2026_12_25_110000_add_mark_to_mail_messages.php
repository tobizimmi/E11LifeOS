<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the member decided about a mail with one tap: to-do (with its task), for later or unimportant.
     */
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->string('mark', 12)->nullable()->after('category_reason');
            $table->timestamp('marked_at')->nullable()->after('mark');
            $table->foreignId('task_id')->nullable()->after('processed_as')->constrained('items')->nullOnDelete();
            $table->index(['mail_account_id', 'folder', 'mark']);
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('task_id');
            $table->dropIndex(['mail_account_id', 'folder', 'mark']);
            $table->dropColumn(['mark', 'marked_at']);
        });
    }
};
