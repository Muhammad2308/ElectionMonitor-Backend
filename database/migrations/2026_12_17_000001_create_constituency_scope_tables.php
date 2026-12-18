<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('constituencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('state_id')->constrained('states')->restrictOnDelete();
            $table->foreignId('election_id')->constrained('elections')->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['state_id', 'election_id', 'code'], 'uq_constituency_state_election_code');
            $table->unique(['state_id', 'election_id', 'name'], 'uq_constituency_state_election_name');
            $table->unique(['state_id', 'election_id', 'id'], 'uq_constituency_state_election_id');
            $table->index(['state_id', 'election_id', 'is_active'], 'idx_constituency_scope_active');
        });

        // A constituency may span whole LGAs or only selected wards in an LGA.
        Schema::create('constituency_lgas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('constituency_id')->constrained('constituencies')->cascadeOnDelete();
            $table->foreignId('lga_id')->constrained('lgas')->restrictOnDelete();
            $table->enum('coverage', ['whole_lga', 'selected_wards'])->default('whole_lga');
            $table->timestamps();
            $table->unique(['constituency_id', 'lga_id'], 'uq_constituency_lga');
        });

        Schema::create('constituency_wards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('constituency_id')->constrained('constituencies')->cascadeOnDelete();
            $table->foreignId('ward_id')->constrained('wards')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['constituency_id', 'ward_id'], 'uq_constituency_ward');
        });

        Schema::create('election_schedule_verification_constituencies', function (Blueprint $table) {
            $table->id();
            // Explicit short constraint names: the auto-generated ones exceed
            // MySQL's 64-character identifier limit for this table.
            $table->foreignId('election_schedule_verification_id')
                ->constrained('election_schedule_verifications', 'id', 'esv_constituency_schedule_fk')
                ->cascadeOnDelete();
            $table->foreignId('constituency_id')
                ->constrained('constituencies', 'id', 'esv_constituency_fk')
                ->restrictOnDelete();
            $table->timestamps();
            $table->unique(
                ['election_schedule_verification_id', 'constituency_id'],
                'uq_schedule_verification_constituency'
            );
        });

        Schema::table('contestant_registrations', function (Blueprint $table) {
            $table->foreignId('constituency_id')->nullable()->after('state_id')
                ->constrained('constituencies')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE contestant_registrations ADD CONSTRAINT fk_contestant_constituency_scope FOREIGN KEY (state_id, election_id, constituency_id) REFERENCES constituencies(state_id, election_id, id)');

        // Keep legacy non-constituency registrations unique while allowing a
        // party to register separate candidates for distinct seats.
        Schema::table('contestant_registrations', function (Blueprint $table) {
            $table->dropUnique('uq_contestant_party_state_type');
            $table->unsignedBigInteger('constituency_key')->virtualAs('COALESCE(constituency_id, 0)');
            $table->unique(
                ['organisation_id', 'state_id', 'election_type', 'constituency_key'],
                'uq_contestant_party_state_type_constituency'
            );
        });

        // Backfill old rows only where their schedule/election has exactly one
        // configured constituency. Ambiguous legacy rows remain unassigned.
        DB::statement("UPDATE contestant_registrations cr JOIN (SELECT state_id, election_id, MIN(id) AS constituency_id, COUNT(*) AS total FROM constituencies GROUP BY state_id, election_id) c ON c.state_id = cr.state_id AND c.election_id = cr.election_id AND c.total = 1 SET cr.constituency_id = c.constituency_id WHERE cr.constituency_id IS NULL AND cr.election_type IN ('senate', 'house_of_reps', 'state_assembly')");
    }

    public function down(): void
    {
        Schema::table('contestant_registrations', function (Blueprint $table) {
            $table->dropUnique('uq_contestant_party_state_type_constituency');
            $table->dropColumn('constituency_key');
            $table->dropForeign('fk_contestant_constituency_scope');
            $table->dropConstrainedForeignId('constituency_id');
            $table->unique(['organisation_id', 'state_id', 'election_type'], 'uq_contestant_party_state_type');
        });

        Schema::dropIfExists('election_schedule_verification_constituencies');
        Schema::dropIfExists('constituency_wards');
        Schema::dropIfExists('constituency_lgas');
        Schema::dropIfExists('constituencies');
    }
};
