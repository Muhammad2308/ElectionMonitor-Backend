<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Seeds the lgas table from the nigerian-local-government-areas dataset
 * (states data/lgas.json), linking every LGA to its state via iso_code.
 *
 * Runs in place: existing LGAs are matched by state + normalised name and have
 * their coordinates filled in; only genuinely missing LGAs are inserted. The
 * app's existing lowercase-hyphen names are preserved — the dataset spells 37
 * LGAs differently, so those are mapped through NAME_ALIASES below rather than
 * creating duplicates.
 */
return new class extends Migration
{
    /**
     * Dataset name (state_code + lowercased-hyphenated name) => the name already
     * used in this database, for the 37 spelling variants between the two sources.
     *
     * @var array<string, array<string, string>>
     */
    private const NAME_ALIASES = [
        'AB' => ['obi-ngwa' => 'obingwa'],
        'FC' => ['abuja' => 'abuja-municipal'],
        'BA' => ['damban' => 'dambam', 'jama-are' => "jama'are"],
        'CR' => ['calabar-municipal' => 'calabar-municipality'],
        'ED' => ['uhunmwonde' => 'uhunmwode'],
        'GO' => ['yamaltu-deba' => 'yalmaltu-deba'],
        'IM' => ['owerri-municipal' => 'owerri-urban'],
        'JI' => ['biriniwa' => 'birniwa', 'kiri-kasama' => 'kirika-samma'],
        'KD' => ['jema-a' => "jema'a"],
        'KN' => ['dambatta' => 'danbata', 'dawakin-kudu' => 'dawaki-kudu', 'dawakin-tofa' => 'dawaki-tofa'],
        'KT' => ['mai-adua' => "mai'adua"],
        'KE' => ['arewa-dandi' => 'arewa', 'danko-wasagu' => 'wasagu-danko'],
        'KO' => ['kogi' => 'koton-karfe'],
        'KW' => ['pategi' => 'patigi'],
        'LA' => ['ifako-ijaiye' => 'ifako-ijaye'],
        'NA' => ['nasarawa-egon' => 'nasarawa-eggon'],
        'NI' => ['edati' => 'edatti'],
        'OG' => ['ogun-waterside' => 'ogun-water-side', 'shagamu' => 'sagamu', 'yewa-north' => 'yewa-egbado-north', 'yewa-south' => 'yewa-egbado-south'],
        'ON' => ['ile-oluji-okeigbo' => 'ileoluji-okeigbo'],
        'OS' => ['aiyedire' => 'ayedire', 'atakunmosa-east' => 'atakumosa-east', 'atakunmosa-west' => 'atakumosa-west'],
        'OY' => ['ogbomosho-north' => 'ogbomoso-north', 'ogbomosho-south' => 'ogbomoso-south', 'oorelope' => 'orelope'],
        'PL' => ['barkin-ladi' => 'barikin-ladi', 'qua-an-pan' => "qua'an-pan"],
        'SO' => ['wamako' => 'wamakko'],
        'ZA' => ['birnin-magaji-kiyaw' => 'birnin-magaji'],
    ];

    public function up(): void
    {
        $records = json_decode(File::get($this->sourcePath()), true);
        $stateIdsByCode = DB::table('states')->pluck('id', 'iso_code')->all();
        $now = now();

        foreach ($records as $record) {
            $stateId = $stateIdsByCode[$record['state_code']] ?? null;
            if ($stateId === null) {
                continue; // No matching state in this database.
            }

            $slug = $this->slug($record['name']);
            $name = self::NAME_ALIASES[$record['state_code']][$slug] ?? $slug;

            $match = ['state_id' => $stateId, 'name' => $name];
            $values = [
                'latitude'     => $record['latitude'] ?? null,
                'longitude'    => $record['longitude'] ?? null,
                'wiki_data_id' => $record['wikiDataId'] ?? null,
            ];

            if (DB::table('lgas')->where($match)->exists()) {
                DB::table('lgas')->where($match)->update($values + ['updated_at' => $now]);
            } else {
                DB::table('lgas')->insert($match + $values + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('lgas')->update([
            'latitude'     => null,
            'longitude'    => null,
            'wiki_data_id' => null,
        ]);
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
