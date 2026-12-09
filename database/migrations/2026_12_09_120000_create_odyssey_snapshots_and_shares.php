<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshots keep a dated copy of a member's whole three-plan set (manual or the yearly
     * automatic one) so they can look back at "how I thought a year ago". Shares let a member grant
     * one or more household members read-only access to their Odyssey plans.
     */
    public function up(): void
    {
        Schema::create('odyssey_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->nullOnDelete();
            $table->date('captured_on');
            $table->string('reason', 20)->default('manual');
            $table->text('payload')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'captured_on']);
        });

        Schema::create('odyssey_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('viewer_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['owner_user_id', 'viewer_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odyssey_shares');
        Schema::dropIfExists('odyssey_snapshots');
    }
};
