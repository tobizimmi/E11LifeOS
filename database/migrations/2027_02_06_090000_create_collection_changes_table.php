<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a member changed in a table last, so that it can be taken back and done again.
     */
    public function up(): void
    {
        Schema::create('collection_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('collection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('step');
            $table->string('kind', 20);
            $table->longText('data');
            $table->boolean('undone')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'collection_id', 'undone']);
            $table->index('step');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_changes');
    }
};
