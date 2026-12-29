<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the geographic fields carried by the nigerian-local-government-areas
 * dataset (latitude, longitude and the Wikidata id) to the lgas table so the
 * LGA reference data can store coordinates alongside the name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lgas', function (Blueprint $table) {
            if (! Schema::hasColumn('lgas', 'latitude')) {
                $table->decimal('latitude', 10, 8)->nullable();
            }
            if (! Schema::hasColumn('lgas', 'longitude')) {
                $table->decimal('longitude', 11, 8)->nullable();
            }
            if (! Schema::hasColumn('lgas', 'wiki_data_id')) {
                $table->string('wiki_data_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('lgas', function (Blueprint $table) {
            foreach (['latitude', 'longitude', 'wiki_data_id'] as $column) {
                if (Schema::hasColumn('lgas', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
