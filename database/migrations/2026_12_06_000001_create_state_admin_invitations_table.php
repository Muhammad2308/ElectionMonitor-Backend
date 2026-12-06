<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_lga_assignments', function (Blueprint $table) {
            $table->dropForeign('fk_admin_lga_assigned_by');
            $table->foreignId('platform_assigned_by')->nullable()->after('assigned_by')->constrained('users')->nullOnDelete();
        });

        DB::statement('ALTER TABLE admin_lga_assignments MODIFY assigned_by BIGINT UNSIGNED NULL');
        DB::statement('
            ALTER TABLE admin_lga_assignments
            ADD CONSTRAINT fk_admin_lga_assigned_by
            FOREIGN KEY (tenant_id, assigned_by) REFERENCES users(tenant_id, id)
            ON DELETE CASCADE
        ');

        Schema::create('state_admin_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('state_id')->constrained('states')->restrictOnDelete();
            $table->foreignId('lga_id')->constrained('lgas')->restrictOnDelete();
            $table->foreignId('election_schedule_id')->nullable()->constrained('election_schedules')->nullOnDelete();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->string('email');
            $table->char('token_hash', 64)->nullable()->unique();
            $table->enum('status', ['pending', 'accepted'])->default('pending');
            $table->enum('delivery_status', ['pending', 'sent', 'failed'])->default('pending');
            $table->string('delivery_error')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('accepted_at')->nullable();
            $table->timestamps();

            $table->unique('user_id');
            $table->index(['status', 'expires_at']);
            $table->index(['election_schedule_id', 'created_at']);
        });

        DB::statement('
            ALTER TABLE state_admin_invitations
            ADD CONSTRAINT fk_state_admin_invitation_tenant_user
            FOREIGN KEY (tenant_id, user_id) REFERENCES users(tenant_id, id)
            ON DELETE CASCADE
        ');
    }

    public function down(): void
    {
        if (DB::table('admin_lga_assignments')->whereNull('assigned_by')->exists()) {
            throw new RuntimeException(
                'Cannot roll back state-admin invitations while platform-created LGA assignments exist. Reassign or remove those assignments first.'
            );
        }

        Schema::dropIfExists('state_admin_invitations');

        Schema::table('admin_lga_assignments', function (Blueprint $table) {
            $table->dropForeign(['platform_assigned_by']);
            $table->dropColumn('platform_assigned_by');
        });

        DB::statement('ALTER TABLE admin_lga_assignments MODIFY assigned_by BIGINT UNSIGNED NOT NULL');
    }
};
