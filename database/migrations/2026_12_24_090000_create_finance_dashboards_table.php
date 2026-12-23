<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('finance_dashboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('icon', 16)->nullable();
            // Cards in their order: [{key, size}]; scope: what counts (see FinanceScope).
            $table->json('widgets');
            $table->json('scope')->nullable();
            $table->string('range', 8)->default('1y');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('transactions', function (Blueprint $table) {
            // "Not tax-relevant": the booking is no longer suggested.
            $table->boolean('tax_ignored')->default(false);
        });

        Schema::table('users', function (Blueprint $table) {
            // Mark bookings of payees that were tax-relevant before on their own.
            $table->boolean('tax_auto_mark')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('finance_dashboards');
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('tax_ignored'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('tax_auto_mark'));
    }
};
