<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->json('more_phones')->nullable()->after('phone');
            $table->json('more_emails')->nullable()->after('email');
            $table->string('circle', 24)->nullable()->after('relation');
            $table->unsignedSmallInteger('keep_in_touch_days')->nullable()->after('remind_days');
            $table->boolean('call_hint')->default(true)->after('keep_in_touch_days');
        });

        Schema::create('contact_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('visibility', 16)->default('private');
            $table->string('kind', 16)->default('note');
            $table->string('direction', 8)->nullable();
            $table->text('body')->nullable();
            $table->dateTime('happened_at');
            $table->boolean('pinned')->default(false);
            $table->boolean('on_call')->default(false);
            $table->boolean('confidential')->default(false);
            $table->date('remind_on')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->timestamps();
            $table->index(['contact_id', 'happened_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn(['more_phones', 'more_emails', 'circle', 'keep_in_touch_days', 'call_hint']));
    }
};
