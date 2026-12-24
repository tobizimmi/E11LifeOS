<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The inbox sorts itself: a group per mail with its reason, own rules, archive periods per
     * account, snoozed mails and a log of moves that can be undone.
     */
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->string('category', 12)->nullable()->after('folder');
            $table->string('category_reason', 20)->nullable()->after('category');
            // Keyed hash of the sender address (which itself is encrypted), to find all mails of a sender.
            $table->string('sender_hash', 40)->nullable()->after('from_name');
            $table->timestamp('snoozed_until')->nullable()->after('date');
            // Back from being snoozed and not opened yet: shown on top.
            $table->timestamp('woken_at')->nullable()->after('snoozed_until');
            $table->index(['mail_account_id', 'folder', 'category']);
            $table->index(['mail_account_id', 'sender_hash']);
            $table->index('snoozed_until');
        });

        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->string('archive_folder')->nullable()->after('signature');
            // off, suggest (only proposes) or auto (moves by itself).
            $table->string('tidy_mode', 10)->default('suggest')->after('archive_folder');
            $table->json('tidy_days')->nullable()->after('tidy_mode');
            $table->json('notify_groups')->nullable()->after('notify_new_mail');
        });

        Schema::create('mail_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mail_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('field', 12);
            $table->text('value');
            $table->string('category', 12)->nullable();
            $table->json('actions')->nullable();
            $table->unsignedInteger('hits')->default(0);
            $table->timestamps();
        });

        Schema::create('mail_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_account_id')->constrained()->cascadeOnDelete();
            $table->string('message_id', 998)->nullable();
            $table->string('from_folder');
            $table->string('to_folder');
            $table->string('category', 12)->nullable();
            $table->text('sender')->nullable();
            $table->text('subject')->nullable();
            $table->timestamp('mail_date')->nullable();
            $table->boolean('automatic')->default(false);
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['mail_account_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('mail_groups')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('mail_groups'));
        Schema::dropIfExists('mail_moves');
        Schema::dropIfExists('mail_rules');
        Schema::table('mail_accounts', fn (Blueprint $table) => $table->dropColumn(['archive_folder', 'tidy_mode', 'tidy_days', 'notify_groups']));
        Schema::table('mail_messages', function (Blueprint $table) {
            // The foreign key keeps using the older indexes that start with the account.
            $table->dropIndex(['mail_account_id', 'folder', 'category']);
            $table->dropIndex(['mail_account_id', 'sender_hash']);
            $table->dropIndex(['snoozed_until']);
            $table->dropColumn(['category', 'category_reason', 'sender_hash', 'snoozed_until', 'woken_at']);
        });
    }
};
