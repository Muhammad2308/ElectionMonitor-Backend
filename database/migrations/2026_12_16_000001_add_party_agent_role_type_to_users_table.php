<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the `party_agent` value to the users.role_type enum.
 *
 * A party agent is a field operative with the same capabilities as an
 * observer (the User::isObserverLike() helper treats both identically),
 * but is stored as its own role so it can be reported, filtered, and
 * user-coded independently.
 */
return new class extends Migration
{
    private const ROLE_TYPE_ENUM_WITH_PARTY_AGENT =
        "ENUM('cybernet_superadmin','national_master_admin','state_master_admin','state_admin','observer','party_agent')";

    private const ROLE_TYPE_ENUM_LEGACY =
        "ENUM('cybernet_superadmin','national_master_admin','state_master_admin','state_admin','observer')";

    public function up(): void
    {
        // doctrine/dbal (required by Schema::table()->change()) isn't installed,
        // so the enum is extended with raw SQL.
        DB::statement('ALTER TABLE users MODIFY role_type ' . self::ROLE_TYPE_ENUM_WITH_PARTY_AGENT . ' NOT NULL');
    }

    public function down(): void
    {
        // Fails if party_agent rows still exist, which is the safe default:
        // reclassify them to observer before rolling back.
        DB::statement('ALTER TABLE users MODIFY role_type ' . self::ROLE_TYPE_ENUM_LEGACY . ' NOT NULL');
    }
};
