<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the `lga_agent` and `ward_agent` values to the users.role_type enum.
 *
 * Both are field operatives with the same capabilities as an observer
 * (User::isObserverLike() treats them identically), but stored as their own
 * roles so they can be reported, filtered, and user-coded independently.
 */
return new class extends Migration
{
    private const ROLE_TYPE_ENUM_WITH_AGENTS =
        "ENUM('cybernet_superadmin','national_master_admin','state_master_admin','state_admin','observer','party_agent','lga_agent','ward_agent')";

    private const ROLE_TYPE_ENUM_WITHOUT_AGENTS =
        "ENUM('cybernet_superadmin','national_master_admin','state_master_admin','state_admin','observer','party_agent')";

    public function up(): void
    {
        // doctrine/dbal (required by Schema::table()->change()) isn't installed,
        // so the enum is extended with raw SQL.
        DB::statement('ALTER TABLE users MODIFY role_type ' . self::ROLE_TYPE_ENUM_WITH_AGENTS . ' NOT NULL');
    }

    public function down(): void
    {
        // Fails if lga_agent/ward_agent rows still exist, which is the safe
        // default: reclassify them before rolling back.
        DB::statement('ALTER TABLE users MODIFY role_type ' . self::ROLE_TYPE_ENUM_WITHOUT_AGENTS . ' NOT NULL');
    }
};
