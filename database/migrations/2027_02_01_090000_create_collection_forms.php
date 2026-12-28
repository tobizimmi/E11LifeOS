<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->text('token_encrypted');
            $table->string('title', 150);
            $table->text('intro')->nullable();
            $table->json('fields');
            $table->unsignedInteger('max_entries');
            $table->unsignedInteger('received')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::table('collections', fn (Blueprint $table) => $table->boolean('map_enabled')->default(false));
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_forms');
        Schema::table('collections', fn (Blueprint $table) => $table->dropColumn('map_enabled'));
    }
};
