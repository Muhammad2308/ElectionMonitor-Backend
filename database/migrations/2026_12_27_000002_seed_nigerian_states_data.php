<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Seeds the states table from the nigerian-local-government-areas dataset
 * (states data/lgas.json), which groups every LGA under its state.
 *
 * States are matched by ISO 3166-2:NG code (states.iso_code === the dataset's
 * state_code); existing rows are never renamed. Only genuinely missing states
 * are inserted, named with the app's lowercase-hyphen convention.
 */
return new class extends Migration
{
    /**
     * The dataset names the Federal Capital Territory in full; the app stores it
     * as "abuja" (iso_code FC).
     */
    private const NAME_OVERRIDES = [
        'FC' => 'abuja',
    ];

    public function up(): void
    {
        $records = json_decode(File::get($this->sourcePath()), true);

        $states = [];
        foreach ($records as $record) {
            $states[$record['state_code']] ??= $record['state_name'];
        }

        foreach ($states as $code => $name) {
            $slug = self::NAME_OVERRIDES[$code] ?? $this->slug($name);

            $exists = DB::table('states')->where('iso_code', $code)->exists()
                || DB::table('states')->where('name', $slug)->exists();

            if ($exists) {
                continue;
            }

            DB::table('states')->insert([
                'name'       => $slug,
                'iso_code'   => $code,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to reverse: existing states are left untouched and only states
        // that were missing on a fresh database would have been inserted.
    }

    private function sourcePath(): string
    {
        $candidates = [
            database_path('data/nigeria/lgas.json'),
            base_path('../states data/lgas.json'),
        ];

        foreach ($candidates as $path) {
            if (File::exists($path)) {
                return $path;
            }
        }

        throw new RuntimeException('Nigeria LGA source data not found. Looked in: '.implode(', ', $candidates));
    }

    private function slug(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($value))), '-');
    }
};
