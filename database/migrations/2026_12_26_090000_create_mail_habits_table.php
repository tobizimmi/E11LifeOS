<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How often in a row a member marked the mails of a sender the same way, to offer a rule for it.
     */
    public function up(): void
    {
        Schema::create('mail_habits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('sender_hash', 40);
            $table->string('mark', 12);
            $table->unsignedSmallInteger('times')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'sender_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_habits');
    }
};
