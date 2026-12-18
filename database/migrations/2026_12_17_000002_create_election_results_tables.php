<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EC08 election-result capture.
 *
 * A field operative (observer / party agent) uploads a photo of the polling
 * unit's EC08 summary sheet. A state reviewer verifies the upload and keys the
 * summary totals (accredited, valid, rejected, votes cast); the results
 * dashboard then accumulates those totals across every polling unit in scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('election_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // RESTRICT: tenant removal only happens via tenant:purge.
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();

            $table->foreignId('submitted_by');
            $table->foreignId('polling_unit_id')->constrained('polling_units')->restrictOnDelete();
            $table->unsignedBigInteger('assignment_id')->nullable();
            $table->unsignedBigInteger('election_schedule_id')->nullable();

            // Optional capture provenance (the EC08 upload itself is the source of truth).
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->decimal('accuracy_m', 8, 2)->nullable();
            $table->dateTime('captured_at');

            $table->enum('status', ['pending', 'verified', 'rejected'])->default('pending');

            // Summary totals keyed by the verifier straight from the EC08 sheet.
            $table->unsignedInteger('accredited_voters')->nullable();
            $table->unsignedInteger('total_valid_votes')->nullable();
            $table->unsignedInteger('rejected_ballots')->nullable();
            $table->unsignedInteger('total_votes_cast')->nullable();

            $table->foreignId('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();

            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'polling_unit_id']);
        });

        // Target for the composite photo FK below, so a photo can only point at
        // a result in its own tenant.
        DB::statement('ALTER TABLE election_results ADD UNIQUE KEY uq_election_results_tenant_id (tenant_id, id)');

        DB::statement("
            ALTER TABLE election_results
            ADD CONSTRAINT fk_election_results_submitter
            FOREIGN KEY (tenant_id, submitted_by) REFERENCES users(tenant_id, id)
        ");

        DB::statement("
            ALTER TABLE election_results
            ADD CONSTRAINT fk_election_results_reviewer
            FOREIGN KEY (tenant_id, reviewed_by) REFERENCES users(tenant_id, id)
        ");

        DB::statement("
            ALTER TABLE election_results
            ADD CONSTRAINT fk_election_results_assignment
            FOREIGN KEY (tenant_id, assignment_id) REFERENCES observer_assignments(tenant_id, id)
        ");

        DB::statement("
            ALTER TABLE election_results
            ADD CONSTRAINT fk_election_results_schedule
            FOREIGN KEY (election_schedule_id) REFERENCES election_schedules(id)
        ");

        Schema::create('election_result_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('result_id');
            $table->string('storage_path', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamps();

            $table->index('result_id');
        });

        DB::statement("
            ALTER TABLE election_result_photos
            ADD CONSTRAINT fk_election_result_photo_result
            FOREIGN KEY (tenant_id, result_id) REFERENCES election_results(tenant_id, id)
            ON DELETE RESTRICT
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('election_result_photos');
        Schema::dropIfExists('election_results');
    }
};
