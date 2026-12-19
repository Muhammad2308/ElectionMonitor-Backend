<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-party EC08 result capture.
 *
 * Adds a party reference table, a per-schedule ballot, and the child table that
 * stores each party's vote count on a result. The four EC08 summary totals stay
 * on election_results; the party breakdown lives here so a party is never a
 * fixed column.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Canonical party list (platform-level, matching organisations/elections).
        Schema::create('parties', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('short_code', 20)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Which parties contest a given election schedule (the ballot).
        Schema::create('election_schedule_parties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('election_schedule_id');
            $table->unsignedBigInteger('party_id');
            $table->timestamps();

            $table->unique(['election_schedule_id', 'party_id'], 'uq_schedule_party');
            $table->index('party_id');
        });

        DB::statement('
            ALTER TABLE election_schedule_parties
            ADD CONSTRAINT fk_schedule_party_schedule
            FOREIGN KEY (election_schedule_id) REFERENCES election_schedules(id) ON DELETE CASCADE
        ');

        DB::statement('
            ALTER TABLE election_schedule_parties
            ADD CONSTRAINT fk_schedule_party_party
            FOREIGN KEY (party_id) REFERENCES parties(id) ON DELETE CASCADE
        ');

        // One row per party counted on an EC08 result.
        Schema::create('election_result_party_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('election_result_id');
            $table->unsignedBigInteger('party_id');
            $table->unsignedInteger('votes')->default(0);
            $table->timestamps();

            $table->unique(['election_result_id', 'party_id'], 'uq_result_party');
            $table->index(['tenant_id', 'party_id']);
        });

        // Composite target so a party vote can only point at a result in its own tenant.
        DB::statement('ALTER TABLE election_result_party_votes ADD UNIQUE KEY uq_result_party_votes_tenant_id (tenant_id, id)');

        DB::statement('
            ALTER TABLE election_result_party_votes
            ADD CONSTRAINT fk_result_party_vote_result
            FOREIGN KEY (tenant_id, election_result_id) REFERENCES election_results(tenant_id, id)
            ON DELETE RESTRICT
        ');

        DB::statement('
            ALTER TABLE election_result_party_votes
            ADD CONSTRAINT fk_result_party_vote_party
            FOREIGN KEY (party_id) REFERENCES parties(id) ON DELETE RESTRICT
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('election_result_party_votes');
        Schema::dropIfExists('election_schedule_parties');
        Schema::dropIfExists('parties');
    }
};
