<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('contestant_registration_id')->nullable()->after('tenant_id');
            $table->index(['tenant_id', 'contestant_registration_id'], 'idx_users_contestant_registration');
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT fk_users_contestant_registration_tenant FOREIGN KEY (tenant_id, contestant_registration_id) REFERENCES contestant_registrations(tenant_id, id)");

        Schema::table('polling_unit_submissions', function (Blueprint $table) {
            $table->foreignId('assignment_id')->nullable()->after('submitted_by');
            $table->foreignId('election_schedule_id')->nullable()->after('assignment_id');
        });
        DB::statement("ALTER TABLE observer_assignments ADD UNIQUE KEY uq_observer_assignments_tenant_id (tenant_id, id)");
        DB::statement("ALTER TABLE polling_unit_submissions ADD CONSTRAINT fk_pu_sub_assignment FOREIGN KEY (tenant_id, assignment_id) REFERENCES observer_assignments(tenant_id, id)");
        DB::statement("ALTER TABLE polling_unit_submissions ADD CONSTRAINT fk_pu_sub_schedule FOREIGN KEY (election_schedule_id) REFERENCES election_schedules(id)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE polling_unit_submissions DROP FOREIGN KEY fk_pu_sub_schedule');
        DB::statement('ALTER TABLE polling_unit_submissions DROP FOREIGN KEY fk_pu_sub_assignment');
        DB::statement('ALTER TABLE observer_assignments DROP INDEX uq_observer_assignments_tenant_id');
        Schema::table('polling_unit_submissions', function (Blueprint $table) {
            $table->dropColumn(['assignment_id', 'election_schedule_id']);
        });

        DB::statement('ALTER TABLE users DROP FOREIGN KEY fk_users_contestant_registration_tenant');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('idx_users_contestant_registration');
            $table->dropColumn('contestant_registration_id');
        });
    }
};
