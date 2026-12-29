<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1 — self-registration scope on election_schedules (plan D1 / §5.2).
 *
 * Adds the columns a `state_master_admin` populates when self-registering the
 * granular, location-specific races (chairmanship per LGA, councillorship per
 * ward). Every column is nullable or defaulted so the existing super-admin
 * "official schedule + verify" path and all downstream consumers
 * (state-elections/schedules, assignments, coverage, inbox notifications)
 * keep working unchanged.
 *
 * Explicit short constraint names are used because auto-generated ones can
 * exceed MySQL's 64-character identifier limit on this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('election_schedules', function (Blueprint $table) {
            // NULL for state-wide / national schedules and for LGA/ward-only races.
            $table->foreignId('constituency_id')->nullable()->after('state_id')
                ->constrained('constituencies', 'id', 'es_constituency_fk')
                ->restrictOnDelete();

            // Geographic anchor for chairmanship (LGA-level races).
            $table->foreignId('lga_id')->nullable()->after('constituency_id')
                ->constrained('lgas', 'id', 'es_lga_fk')
                ->restrictOnDelete();

            // Geographic anchor for councillorship (ward-level races).
            $table->foreignId('ward_id')->nullable()->after('lga_id')
                ->constrained('wards', 'id', 'es_ward_fk')
                ->restrictOnDelete();

            // Provenance: super-admin platform schedules vs master-admin self-registration.
            $table->enum('registration_source', ['platform', 'state_master_admin'])
                ->default('platform')
                ->after('status');

            // Who authored a self-registered schedule (null for platform schedules).
            $table->foreignId('registered_by')->nullable()->after('set_by')
                ->constrained('users', 'id', 'es_registered_by_fk')
                ->nullOnDelete();

            // Supports the application-level anti-duplicate check for the
            // (election, state, constituency, lga, ward) registration tuple.
            $table->index(
                ['election_id', 'state_id', 'constituency_id', 'lga_id', 'ward_id'],
                'idx_schedule_registration_scope'
            );
        });
    }

    public function down(): void
    {
        Schema::table('election_schedules', function (Blueprint $table) {
            $table->dropIndex('idx_schedule_registration_scope');

            $table->dropForeign('es_registered_by_fk');
            $table->dropColumn('registered_by');

            $table->dropColumn('registration_source');

            $table->dropForeign('es_ward_fk');
            $table->dropColumn('ward_id');

            $table->dropForeign('es_lga_fk');
            $table->dropColumn('lga_id');

            $table->dropForeign('es_constituency_fk');
            $table->dropColumn('constituency_id');
        });
    }
};
