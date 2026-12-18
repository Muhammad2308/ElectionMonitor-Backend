<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * State administrator verification of an election schedule.
 *
 * The Super Admin publishes an election schedule; the state administrator of
 * the affected state confirms ("verifies") it and narrows the polling-unit
 * scope (LGAs and wards) that the state will observe. A verified schedule is
 * what observers in the state can be assigned to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('election_schedule_verifications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('state_id')->constrained('states')->cascadeOnDelete();
            $table->foreignId('election_schedule_id')
                  ->constrained('election_schedules')
                  ->cascadeOnDelete();

            $table->enum('status', ['pending', 'verified'])->default('pending');

            // Explicit scope chosen by the state administrator. NULL means the
            // whole state (every LGA / ward) is in scope for this election.
            $table->json('scope_lga_ids')->nullable();
            $table->json('scope_ward_ids')->nullable();

            $table->text('note')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable();

            $table->timestamps();

            $table->unique(['tenant_id', 'election_schedule_id'], 'uq_election_verify_tenant');
            $table->index(['state_id', 'election_schedule_id'], 'idx_election_verify_state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('election_schedule_verifications');
    }
};
