<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A separately paid contestant engagement for one party, state and election type.
 * The unique party/state/type key enforces the product rule under concurrent requests.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contestant_registrations')) {
            $partialMigrationIndexExists = DB::table('information_schema.statistics')
                ->whereRaw('table_schema = DATABASE()')
                ->where('table_name', 'contestant_registrations')
                ->where('index_name', 'uq_contestant_party_state_type')
                ->exists();

            if (! $partialMigrationIndexExists || DB::table('contestant_registrations')->exists()) {
                throw new RuntimeException(
                    'contestant_registrations already exists and is not an empty partial table from this migration; inspect it before retrying.'
                );
            }

            Schema::drop('contestant_registrations');
        }

        Schema::create('contestant_registrations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete();
            $table->foreignId('state_id')->constrained('states')->restrictOnDelete();
            $table->unsignedBigInteger('election_schedule_id');
            $table->unsignedBigInteger('election_id');
            $table->enum('election_type', [
                'presidential',
                'governorship',
                'senate',
                'house_of_reps',
                'state_assembly',
                'chairmanship',
                'councillor',
            ]);
            $table->string('contestant_name', 255);
            $table->string('contestant_reference', 100)->nullable();
            $table->enum('payment_status', ['pending', 'confirmed', 'failed', 'refunded'])->default('pending');
            $table->string('payment_reference', 150)->nullable();
            $table->foreignId('payment_confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('payment_confirmed_at')->nullable();
            $table->enum('status', ['pending_payment', 'active', 'suspended', 'closed'])->default('pending_payment');
            $table->foreignId('registered_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organisation_id', 'state_id', 'election_type'], 'uq_contestant_party_state_type');
            $table->index(['state_id', 'election_schedule_id', 'status'], 'idx_contestant_registration_scope');
        });

        DB::statement("ALTER TABLE contestant_registrations ADD CONSTRAINT chk_contestant_payment_active CHECK ((status = 'active') = (payment_status = 'confirmed'))");
        $this->addUniqueIndexIfMissing('tenants', 'uq_tenants_org_id_id', ['organisation_id', 'id']);
        $this->addUniqueIndexIfMissing('election_schedules', 'uq_election_schedules_election_id', ['election_id', 'id']);
        $this->addUniqueIndexIfMissing('elections', 'uq_elections_type_id', ['type', 'id']);
        DB::statement('ALTER TABLE contestant_registrations ADD CONSTRAINT fk_contestant_registration_tenant_party FOREIGN KEY (organisation_id, tenant_id) REFERENCES tenants(organisation_id, id)');
        DB::statement('ALTER TABLE contestant_registrations ADD CONSTRAINT fk_contestant_registration_schedule FOREIGN KEY (election_id, election_schedule_id) REFERENCES election_schedules(election_id, id)');
        DB::statement('ALTER TABLE contestant_registrations ADD CONSTRAINT fk_contestant_registration_election_type FOREIGN KEY (election_type, election_id) REFERENCES elections(type, id)');
        Schema::table('contestant_registrations', function (Blueprint $table) {
            $table->unique(['tenant_id', 'id'], 'uq_contestant_registration_tenant_id');
        });
    }

    public function down(): void
    {
        Schema::table('contestant_registrations', function (Blueprint $table) {
            $table->dropUnique('uq_contestant_registration_tenant_id');
        });
        DB::statement('ALTER TABLE contestant_registrations DROP CHECK chk_contestant_payment_active');
        DB::statement('ALTER TABLE contestant_registrations DROP FOREIGN KEY fk_contestant_registration_election_type');
        DB::statement('ALTER TABLE contestant_registrations DROP FOREIGN KEY fk_contestant_registration_schedule');
        DB::statement('ALTER TABLE contestant_registrations DROP FOREIGN KEY fk_contestant_registration_tenant_party');
        DB::statement('ALTER TABLE elections DROP INDEX uq_elections_type_id');
        DB::statement('ALTER TABLE election_schedules DROP INDEX uq_election_schedules_election_id');
        DB::statement('ALTER TABLE tenants DROP INDEX uq_tenants_org_id_id');
        Schema::dropIfExists('contestant_registrations');
    }

    private function addUniqueIndexIfMissing(string $table, string $index, array $columns): void
    {
        $exists = DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();

        if ($exists) {
            return;
        }

        $quotedColumns = implode(', ', array_map(fn (string $column) => "`{$column}`", $columns));
        DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$index}` ({$quotedColumns})");
    }
};
