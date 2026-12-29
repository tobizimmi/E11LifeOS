<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Findings, lab results and doctor's letters of a health profile. The texts are encrypted, and so
     * are the files (disk "secure").
     */
    public function up(): void
    {
        Schema::create('health_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('health_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('health_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16);
            $table->text('title');
            $table->text('doctor')->nullable();
            $table->text('notes')->nullable();
            $table->date('document_on')->nullable();
            $table->string('path');
            $table->text('original_name');
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('size');
            $table->timestamps();
            $table->index(['health_profile_id', 'document_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_documents');
    }
};
