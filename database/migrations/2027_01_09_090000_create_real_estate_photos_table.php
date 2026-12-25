<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pictures of a property: before, building site, pipes in the walls, finished.
        Schema::create('real_estate_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('real_estate_units')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('section', 20)->default('other');
            $table->string('room', 80)->nullable();
            $table->string('note', 500)->nullable();
            $table->date('taken_on')->nullable();
            $table->string('path');
            $table->string('thumb_path');
            $table->unsignedInteger('size')->default(0);
            $table->boolean('starred')->default(false);
            $table->boolean('is_cover')->default(false);
            $table->timestamps();

            $table->index(['real_estate_id', 'section']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_photos');
    }
};
