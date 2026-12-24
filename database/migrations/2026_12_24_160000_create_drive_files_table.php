<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Search index of the network drives: names and paths of all files and – if the member allows it
     * per drive – the text inside documents. The files themselves stay on the drive.
     */
    public function up(): void
    {
        Schema::create('drive_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('network_drive_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('path', 1000);
            $table->char('path_hash', 40);
            $table->boolean('is_dir')->default(false);
            $table->unsignedBigInteger('size')->nullable();
            $table->dateTime('modified_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamp('listed_at')->nullable();
            $table->string('content_state', 10)->nullable();
            $table->longText('content')->nullable();
            $table->unique(['network_drive_id', 'path_hash']);
            $table->index(['network_drive_id', 'is_dir', 'listed_at']);
            $table->index(['network_drive_id', 'content_state']);

            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->fullText('content');
            }
        });

        Schema::table('network_drives', function (Blueprint $table) {
            $table->boolean('search_contents')->default(true);
            $table->timestamp('index_started_at')->nullable();
            $table->timestamp('indexed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('network_drives', function (Blueprint $table) {
            $table->dropColumn(['search_contents', 'index_started_at', 'indexed_at']);
        });
        Schema::dropIfExists('drive_files');
    }
};
