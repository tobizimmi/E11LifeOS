<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Prepared income tax returns: personal data and the member's own figures (both encrypted) on top
     * of what the app collects itself; how the small business is taxed; inputs of the pension comparison.
     */
    public function up(): void
    {
        Schema::create('tax_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->longText('person')->nullable();
            $table->longText('entries')->nullable();
            $table->date('filed_on')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'year']);
        });

        Schema::table('business_profiles', function (Blueprint $table) {
            $table->string('legal_form', 20)->default('trade');
            $table->string('tax_mode', 20)->default('income');
            $table->decimal('partner_share', 5, 2)->default(100);
            $table->unsignedSmallInteger('trade_tax_multiplier')->default(400);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('pension_plan')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('pension_plan'));
        Schema::table('business_profiles', fn (Blueprint $table) => $table->dropColumn(['legal_form', 'tax_mode', 'partner_share', 'trade_tax_multiplier']));
        Schema::dropIfExists('tax_returns');
    }
};
