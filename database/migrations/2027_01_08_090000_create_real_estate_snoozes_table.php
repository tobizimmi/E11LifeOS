<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tasks of a property a member has put off for a while.
        Schema::create('real_estate_snoozes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->boolean('urgent')->default(false);
            $table->date('until');
            $table->timestamps();

            $table->unique(['user_id', 'real_estate_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_snoozes');
    }
};
