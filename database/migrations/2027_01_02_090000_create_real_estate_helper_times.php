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
        // Public time clock of a property: secret link (HMAC plus encrypted copy) and its options.
        Schema::table('real_estates', function (Blueprint $table) {
            $table->string('clock_token', 64)->nullable()->unique();
            $table->text('clock_token_encrypted')->nullable();
            $table->boolean('clock_registration')->default(false);
            $table->boolean('clock_ranking')->default(true);
        });

        // People who help on the building site; they have no account, only a PIN for the time clock.
        Schema::create('real_estate_helpers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('budget_item_id')->nullable()->constrained('real_estate_budget_items')->nullOnDelete();
            $table->string('name');
            $table->decimal('hourly_rate', 8, 2)->default(0);
            // Encrypted, so that the owner can look it up again.
            $table->text('pin');
            $table->boolean('active')->default(true);
            // False until the owner has seen someone who registered at the time clock.
            $table->boolean('confirmed')->default(true);
            $table->timestamps();
        });

        Schema::table('real_estate_invoices', function (Blueprint $table) {
            // Set on the monthly cost of a helper, see App\Support\RealEstate\HelperTime.
            $table->foreignId('helper_id')->nullable()->constrained('real_estate_helpers')->nullOnDelete();
            $table->string('helper_month', 7)->nullable();
        });

        Schema::create('real_estate_time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('helper_id')->constrained('real_estate_helpers')->cascadeOnDelete();
            $table->foreignId('budget_item_id')->nullable()->constrained('real_estate_budget_items')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('real_estate_invoices')->nullOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->unsignedInteger('minutes')->default(0);
            // The rate that applied when the work was done.
            $table->decimal('hourly_rate', 8, 2)->default(0);
            // Unpaid help: counts as hours, not as cost.
            $table->boolean('donated')->default(false);
            $table->string('status', 10)->default('pending');
            $table->string('source', 10)->default('clock');
            $table->string('note', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->index(['real_estate_id', 'started_at']);
            $table->index(['helper_id', 'ended_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('real_estate_time_entries');

        Schema::table('real_estate_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('helper_id');
            $table->dropColumn('helper_month');
        });

        Schema::dropIfExists('real_estate_helpers');

        Schema::table('real_estates', function (Blueprint $table) {
            $table->dropUnique(['clock_token']);
            $table->dropColumn(['clock_token', 'clock_token_encrypted', 'clock_registration', 'clock_ranking']);
        });
    }
};
