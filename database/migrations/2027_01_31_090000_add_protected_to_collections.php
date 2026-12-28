<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Collections with contracts belong to the protected areas from now on, like the contracts overview.
     */
    public function up(): void
    {
        Schema::table('collections', fn (Blueprint $table) => $table->boolean('protected')->default(false));

        DB::table('collections')->whereNull('system_key')
            ->whereIn('id', DB::table('collection_properties')->whereIn('name', ['Provider', 'Anbieter', 'Customer number', 'Kundennummer'])->select('collection_id'))
            ->update(['protected' => true]);
    }

    public function down(): void
    {
        Schema::table('collections', fn (Blueprint $table) => $table->dropColumn('protected'));
    }
};
