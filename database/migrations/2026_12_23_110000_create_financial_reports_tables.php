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
        Schema::create('financial_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('intro')->nullable();
            $table->string('period', 24);
            $table->date('custom_from')->nullable();
            $table->date('custom_to')->nullable();
            // Chosen sections in their order, bank accounts (null: all) and options such as the comparison.
            $table->json('sections');
            $table->json('account_ids')->nullable();
            $table->json('options')->nullable();
            // Schedule: how often, from which day and at what time.
            $table->string('frequency', 16)->default('none');
            $table->date('first_run_on')->nullable();
            $table->string('run_time', 5)->default('07:00');
            $table->dateTime('next_run_at')->nullable()->index();
            $table->dateTime('last_run_at')->nullable();
            $table->boolean('notify')->default(true);
            // Filing in paperless.
            $table->boolean('to_paperless')->default(false);
            $table->foreignId('paperless_instance_id')->nullable()->constrained()->nullOnDelete();
            $table->json('paperless_tag_ids')->nullable();
            $table->unsignedInteger('paperless_correspondent_id')->nullable();
            $table->unsignedInteger('paperless_document_type_id')->nullable();
            $table->timestamps();
        });

        Schema::create('financial_report_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('financial_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->date('period_from');
            $table->date('period_to');
            $table->boolean('scheduled')->default(false);
            $table->string('path')->nullable();
            $table->unsignedInteger('size')->default(0);
            $table->string('paperless_status', 16)->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('financial_report_runs');
        Schema::dropIfExists('financial_reports');
    }
};
