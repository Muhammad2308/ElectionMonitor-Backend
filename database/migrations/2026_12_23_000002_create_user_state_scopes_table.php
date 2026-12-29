<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * user_state_scopes — the states a single user (state master admin) may operate.
 *
 * A state admin is provisioned by the cybernet super admin for one state, but a
 * master admin may legitimately own several states. This pivot records that
 * grant so the active state can be resolved and validated server-side.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_state_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('state_id')->constrained('states')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'state_id'], 'uq_user_state_scope');
        });

        // Backfill: every existing state administrator owns (at least) the state
        // on their user record, which becomes their default landing state.
        //
        // tenant_id is only carried across when the referenced tenant still
        // exists (legacy rows may point at deleted tenants); otherwise it is
        // left NULL so the tenant_id foreign key is never violated.
        DB::statement("
            INSERT INTO user_state_scopes (user_id, state_id, tenant_id, is_default, created_at, updated_at)
            SELECT u.id, u.state_id,
                   (SELECT t.id FROM tenants t WHERE t.id = u.tenant_id),
                   1, NOW(), NOW()
            FROM users u
            WHERE u.state_id IS NOT NULL
              AND u.role_type IN ('state_master_admin', 'state_admin')
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('user_state_scopes');
    }
};
