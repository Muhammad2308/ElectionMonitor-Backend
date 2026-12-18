<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('incident_media')) {
            return;
        }

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $column = DB::selectOne("SHOW COLUMNS FROM `incident_media` WHERE Field = 'id'");
        if ($column && stripos((string) $column->Type, 'char') === false) {
            DB::statement('ALTER TABLE `incident_media` MODIFY COLUMN `id` CHAR(36) NOT NULL');
        }
    }

    public function down(): void
    {
        // No-op: canonical schema uses UUID primary keys for incident_media.
    }
};
