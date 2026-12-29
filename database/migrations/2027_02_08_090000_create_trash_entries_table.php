<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What members deleted during the last 30 days; the contents lie encrypted next to the files.
     */
    public function up(): void
    {
        Schema::create('trash_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->cascadeOnDelete();
            $table->boolean('shared')->default(false);
            $table->string('kind', 60);
            $table->string('area', 20)->nullable();
            $table->text('title');
            $table->unsignedInteger('parts')->default(0);
            $table->unsignedInteger('files')->default(0);
            $table->uuid('folder')->unique();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trash_entries');
    }
};
