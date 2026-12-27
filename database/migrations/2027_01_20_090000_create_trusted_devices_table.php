<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Protected areas: which browsers and app installations may open them, and the one-time codes
     * for a lost phone.
     */
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('token', 64)->unique();
            $table->string('code', 10)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'approved_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('vault_enabled_at')->nullable();
            $table->text('vault_codes')->nullable();
        });

        Schema::table('api_tokens', function (Blueprint $table) {
            $table->timestamp('trusted_at')->nullable();
            $table->string('unlock_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('api_tokens', fn (Blueprint $table) => $table->dropColumn(['trusted_at', 'unlock_hash']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['vault_enabled_at', 'vault_codes']));
        Schema::dropIfExists('trusted_devices');
    }
};
