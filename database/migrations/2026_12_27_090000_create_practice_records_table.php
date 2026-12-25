<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which records are examples for practising, so exactly those can be removed again.
     */
    public function up(): void
    {
        Schema::create('practice_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->unsignedBigInteger('record_id');
            $table->timestamps();
            $table->unique(['kind', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('practice_records');
    }
};
