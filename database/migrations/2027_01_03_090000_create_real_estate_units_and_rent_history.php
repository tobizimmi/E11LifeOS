<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('real_estates', function (Blueprint $table) {
            // The state has set the lower cap for rent increases here (§ 558 Abs. 3 BGB: 15 % instead of 20 %).
            $table->boolean('tight_market')->default(false);
        });

        // Flats and other rentable parts of a property.
        Schema::create('real_estate_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('kind', 20)->default('flat');
            $table->string('floor', 50)->nullable();
            $table->decimal('area', 10, 2)->nullable();
            $table->decimal('rooms', 4, 1)->nullable();
            $table->decimal('target_rent', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['real_estate_id', 'name']);
        });

        // Co-owners with their share; they are the landlords in the lease.
        Schema::create('real_estate_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('address')->nullable();
            $table->decimal('share', 6, 3)->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('real_estate_tenants', function (Blueprint $table) {
            $table->foreignId('unit_id')->nullable()->constrained('real_estate_units')->nullOnDelete();
            $table->date('notice_received_on')->nullable();
            $table->string('notice_by', 10)->nullable();
            $table->string('new_address')->nullable();
            // The lease texts this tenant signed, kept when the texts of the property change later.
            $table->json('lease_texts')->nullable();
        });

        // Every change of the rent; without one the rent of the tenant applies from the start.
        Schema::create('real_estate_rent_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('real_estate_tenants')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->string('status', 10)->default('accepted');
            // When the tenant received the letter.
            $table->date('declared_on')->nullable();
            $table->date('effective_on');
            $table->date('consent_until')->nullable();
            $table->date('lawsuit_until')->nullable();
            $table->decimal('old_cold_rent', 10, 2);
            $table->decimal('new_cold_rent', 10, 2);
            $table->decimal('old_advance', 10, 2)->default(0);
            $table->decimal('new_advance', 10, 2)->default(0);
            $table->json('details')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'effective_on']);
        });

        Schema::create('real_estate_deposit_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('real_estate_tenants')->cascadeOnDelete();
            $table->date('settled_on');
            $table->decimal('deposit', 10, 2)->default(0);
            $table->decimal('interest', 10, 2)->default(0);
            $table->json('deductions')->nullable();
            // Kept back for the utility statement that is still to come.
            $table->decimal('retained', 10, 2)->default(0);
            $table->date('paid_out_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Own texts for the lease and its annexes; without any the built-in texts are used.
        Schema::create('real_estate_lease_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10)->default('clause');
            $table->string('title');
            $table->text('body');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        $this->unitsFromTenants();
    }

    /**
     * Every flat that was only a word at the tenant becomes a unit of its own.
     */
    private function unitsFromTenants(): void
    {
        DB::table('real_estate_tenants')->whereNotNull('unit')->where('unit', '!=', '')->orderBy('id')->each(function (object $tenant): void {
            $name = trim((string) $tenant->unit);

            if ($name === '') {
                return;
            }

            $unit = DB::table('real_estate_units')->where('real_estate_id', $tenant->real_estate_id)->get()->first(fn (object $unit): bool => mb_strtolower($unit->name) === mb_strtolower($name));
            $id = $unit->id ?? DB::table('real_estate_units')->insertGetId([
                'real_estate_id' => $tenant->real_estate_id, 'name' => $name, 'area' => $tenant->area, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('real_estate_tenants')->where('id', $tenant->id)->update(['unit_id' => $id]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('real_estate_lease_texts');
        Schema::dropIfExists('real_estate_deposit_settlements');
        Schema::dropIfExists('real_estate_rent_changes');

        Schema::table('real_estate_tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
            $table->dropColumn(['notice_received_on', 'notice_by', 'new_address', 'lease_texts']);
        });

        Schema::dropIfExists('real_estate_owners');
        Schema::dropIfExists('real_estate_units');

        Schema::table('real_estates', function (Blueprint $table) {
            $table->dropColumn('tight_market');
        });
    }
};
