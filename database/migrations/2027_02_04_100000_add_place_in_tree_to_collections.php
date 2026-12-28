<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Collections stand in the tree next to the pages: below a page and in a chosen order.
     */
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->constrained('items')->nullOnDelete();
            $table->unsignedInteger('position')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('position');
        });
    }
};
