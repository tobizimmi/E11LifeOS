<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What stood in the fields of a record before a member changed them, for 30 days.
     */
    public function up(): void
    {
        Schema::create('record_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->cascadeOnDelete();
            $table->boolean('shared')->default(false);
            $table->string('kind', 60);
            $table->unsignedBigInteger('record_id');
            $table->string('area', 20)->nullable();
            $table->text('title');
            $table->longText('fields');
            $table->timestamp('created_at')->nullable()->index();
            $table->index(['kind', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_versions');
    }
};
