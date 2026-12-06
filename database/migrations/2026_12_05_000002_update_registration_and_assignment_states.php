<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Remove the original generated-column unique key that treated a
        // declined/revoked assignment as an unreusable observer slot.
        if (! $this->hasIndex('observer_assignments', 'idx_obs_assign_tenant_observer')) {
            Schema::table('observer_assignments', function (Blueprint $table) {
                $table->index(['tenant_id', 'observer_id'], 'idx_obs_assign_tenant_observer');
            });
        }

        $hasOriginalUniqueIndex = $this->hasIndex('observer_assignments', 'uq_obs_assign_tenant');
        $hasOriginalScheduleKey = Schema::hasColumn('observer_assignments', 'schedule_key');
        if ($hasOriginalUniqueIndex || $hasOriginalScheduleKey) {
            Schema::table('observer_assignments', function (Blueprint $table) use ($hasOriginalUniqueIndex, $hasOriginalScheduleKey) {
                if ($hasOriginalUniqueIndex) {
                    $table->dropUnique('uq_obs_assign_tenant');
                }
                if ($hasOriginalScheduleKey) {
                    $table->dropColumn('schedule_key');
                }
            });
        }

        DB::statement("ALTER TABLE observer_assignments MODIFY status ENUM('active','recalled','completed','pending_confirmation','accepted','declined') NOT NULL DEFAULT 'pending_confirmation'");
        // Legacy "active" meant assigned, not explicitly accepted. Require
        // the observer to confirm again under the new workflow.
        DB::table('observer_assignments')->where('status', 'active')->update(['status' => 'pending_confirmation']);

        if (! Schema::hasColumn('observer_assignments', 'schedule_key')) {
            Schema::table('observer_assignments', function (Blueprint $table) {
                $table->unsignedBigInteger('schedule_key')->virtualAs('COALESCE(election_schedule_id, 0)');
            });
        }
        // Keep historical assignment rows; controller checks prevent new duplicates.
        if (! $this->hasIndex('observer_assignments', 'idx_obs_assign_slot')) {
            Schema::table('observer_assignments', function (Blueprint $table) {
                $table->index(['tenant_id', 'observer_id', 'polling_unit_id', 'schedule_key'], 'idx_obs_assign_slot');
            });
        }

        Schema::table('observer_assignments', function (Blueprint $table) {
            $table->enum('status', ['pending_confirmation', 'accepted', 'declined', 'recalled', 'completed'])->default('pending_confirmation')->change();
        });
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE observer_assignments MODIFY status ENUM('active','recalled','completed','pending_confirmation','accepted','declined') NOT NULL DEFAULT 'active'");
        DB::table('observer_assignments')->where('status', 'pending_confirmation')->update(['status' => 'active']);
        DB::table('observer_assignments')->where('status', 'accepted')->update(['status' => 'active']);
        DB::table('observer_assignments')->where('status', 'declined')->update(['status' => 'recalled']);
        Schema::table('observer_assignments', function (Blueprint $table) {
            $table->dropIndex('idx_obs_assign_slot');
            $table->dropColumn('schedule_key');
            $table->enum('status', ['active', 'recalled', 'completed'])->default('active')->change();
        });
        if ($this->hasIndex('observer_assignments', 'idx_obs_assign_tenant_observer')) {
            Schema::table('observer_assignments', function (Blueprint $table) {
                $table->dropIndex('idx_obs_assign_tenant_observer');
            });
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }
};
