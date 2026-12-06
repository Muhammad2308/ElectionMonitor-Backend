<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('must_change_password')->default(false)->after('password');
            });
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE state_admin_invitations MODIFY delivery_status ENUM('pending', 'sent', 'failed', 'bypassed') NOT NULL DEFAULT 'pending'"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('state_admin_invitations')
                ->where('delivery_status', 'bypassed')
                ->update(['delivery_status' => 'pending']);

            DB::statement(
                "ALTER TABLE state_admin_invitations MODIFY delivery_status ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending'"
            );
        }

        if (Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('must_change_password');
            });
        }
    }
};
