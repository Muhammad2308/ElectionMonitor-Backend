<?php

namespace App\Modules\ReferenceData\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Seeds Nigeria's National Assembly constituencies into the existing,
 * election-bound `constituencies` table.
 *
 * Only the two datasets that exist in "Constituencies Seeder/" are seeded:
 *   - Senatorial Districts  -> election_id 3 (Senatorial Election)
 *   - Federal Constituencies -> election_id 4 (House of Representatives)
 *
 * State House of Assembly constituencies (election_id 5) are intentionally
 * NOT seeded: the source JSON contains no `state_constituencies` data.
 *
 * LGAs are matched against the already-seeded `lgas` table by normalized name
 * scoped to the state; no duplicate geography rows are created.
 */
class ConstituencySeeder extends Seeder
{
    private const ELECTION_SENATE = 3;

    private const ELECTION_HOUSE_OF_REPS = 4;

    /**
     * The duplicate `north_east_..._codeJason.json` is deliberately excluded to
     * avoid inserting the same North East rows twice.
     */
    private const SOURCE_FILES = [
        'north_central_senetorial_constituencies.json',
        'north_east_senetorial_constituencies.json',
        'north_south_senetorial_constituencies.json',
        'north_west_senetorial_constituencies.json',
        'south_west_senetorial_constituencies.json',
    ];

    /** @var array<int, string> */
    private array $unresolvedLgas = [];

    /** @var array<int, string> */
    private array $missingStates = [];

    public function run(): void
    {
        $directory = base_path('../Constituencies Seeder');

        if (!File::isDirectory($directory)) {
            $this->command->error("Seeder data directory not found at: {$directory}");

            return;
        }

        [$stateMap, $stateIds] = $this->loadStates();
        $lgaMap = $this->loadLgas($stateIds);

        $stats = ['senatorial' => 0, 'federal' => 0, 'lga_links' => 0];

        DB::beginTransaction();

        try {
            foreach (self::SOURCE_FILES as $file) {
                $path = $directory.DIRECTORY_SEPARATOR.$file;

                if (!File::exists($path)) {
                    $this->command->warn("Skipping missing source file: {$file}");

                    continue;
                }

                $data = json_decode(File::get($path), true);

                if (!is_array($data)) {
                    throw new \RuntimeException("Invalid JSON in source file: {$file}");
                }

                foreach ($data as $stateData) {
                    $stateName = $stateData['state'] ?? null;
                    $stateCode = $stateData['state_code'] ?? 'XX';
                    $key = $this->stateKey((string) $stateName);

                    if (!isset($stateMap[$key])) {
                        $this->missingStates[] = (string) $stateName;

                        continue;
                    }

                    $stateId = $stateMap[$key];
                    $stateLgas = $lgaMap[$stateId] ?? [];

                    $stats['senatorial'] += $this->seedSenatorial(
                        $stateId,
                        $stateName,
                        $stateCode,
                        $stateData['senatorial_districts'] ?? [],
                        $stateLgas
                    );

                    $stats['federal'] += $this->seedFederal(
                        $stateId,
                        $stateName,
                        $stateCode,
                        $stateData['federal_constituencies'] ?? [],
                        $stateLgas
                    );
                }

                $this->command->info("Processed zone file: {$file}");
            }

            if (!empty($this->missingStates)) {
                throw new \RuntimeException(
                    'Unresolved states: '.implode(', ', array_unique($this->missingStates))
                );
            }

            if (!empty($this->unresolvedLgas)) {
                throw new \RuntimeException(
                    "Unresolved LGA names (".count($this->unresolvedLgas)."):\n - "
                    .implode("\n - ", array_slice(array_unique($this->unresolvedLgas), 0, 40))
                );
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->command->error('Constituency seeding rolled back: '.$e->getMessage());

            throw $e;
        }

        $stats['lga_links'] = DB::table('constituency_lgas')->count();

        $this->command->info(sprintf(
            'Constituencies seeded -> senatorial: %d, federal: %d, LGA links: %d',
            $stats['senatorial'],
            $stats['federal'],
            $stats['lga_links']
        ));

        $this->reportCoverage();
    }

    /**
     * @param  array<int, array<string, mixed>>  $districts
     * @param  array<string, int>  $lgaMap
     */
    private function seedSenatorial(int $stateId, string $stateName, string $stateCode, array $districts, array $lgaMap): int
    {
        $seeded = 0;

        foreach ($districts as $district) {
            $name = trim((string) ($district['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $code = trim((string) ($district['code'] ?? ''));

            if ($code === '') {
                $code = sprintf('SD/%s/%02d', $stateCode, $seeded + 1);
            }

            $constituencyId = $this->upsertConstituency(
                $stateId,
                self::ELECTION_SENATE,
                $code,
                $name
            );

            $this->linkLgas($constituencyId, $stateName, $district['lgas'] ?? [], $lgaMap);
            $seeded++;
        }

        return $seeded;
    }

    /**
     * Federal constituencies carry no official code in the source JSON, so a
     * stable code is synthesized (the `code` column is NOT NULL and unique per
     * state + election).
     *
     * @param  array<int, array<string, mixed>>  $constituencies
     * @param  array<string, int>  $lgaMap
     */
    private function seedFederal(int $stateId, string $stateName, string $stateCode, array $constituencies, array $lgaMap): int
    {
        $seeded = 0;

        foreach ($constituencies as $constituency) {
            $name = trim((string) ($constituency['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $code = sprintf('FC/%s/%02d', $stateCode, $seeded + 1);

            $constituencyId = $this->upsertConstituency(
                $stateId,
                self::ELECTION_HOUSE_OF_REPS,
                $code,
                $name
            );

            $this->linkLgas($constituencyId, $stateName, $constituency['lgas'] ?? [], $lgaMap);
            $seeded++;
        }

        return $seeded;
    }

    private function upsertConstituency(int $stateId, int $electionId, string $code, string $name): int
    {
        $existingId = DB::table('constituencies')
            ->where('state_id', $stateId)
            ->where('election_id', $electionId)
            ->where('name', $name)
            ->value('id');

        if ($existingId) {
            DB::table('constituencies')->where('id', $existingId)->update([
                'code' => $code,
                'is_active' => true,
                'updated_at' => now(),
            ]);

            return (int) $existingId;
        }

        return (int) DB::table('constituencies')->insertGetId([
            'state_id' => $stateId,
            'election_id' => $electionId,
            'code' => $code,
            'name' => $name,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<int, string>  $lgaNames
     * @param  array<string, int>  $lgaMap
     */
    private function linkLgas(int $constituencyId, string $stateName, array $lgaNames, array $lgaMap): void
    {
        foreach ($lgaNames as $lgaName) {
            $key = $this->lgaKey((string) $lgaName);

            if (!isset($lgaMap[$key])) {
                $this->unresolvedLgas[] = "{$stateName}: {$lgaName}";

                continue;
            }

            DB::table('constituency_lgas')->insertOrIgnore([
                'constituency_id' => $constituencyId,
                'lga_id' => $lgaMap[$key],
                'coverage' => 'whole_lga',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @return array{0: array<string, int>, 1: array<int, int>}
     */
    private function loadStates(): array
    {
        $stateMap = [];
        $stateIds = [];

        foreach (DB::table('states')->select('id', 'name')->get() as $state) {
            $stateMap[$this->normalize($state->name)] = (int) $state->id;
            $stateIds[] = (int) $state->id;
        }

        return [$stateMap, $stateIds];
    }

    /**
     * @param  array<int, int>  $stateIds
     * @return array<int, array<string, int>>
     */
    private function loadLgas(array $stateIds): array
    {
        $lgaMap = [];

        DB::table('lgas')
            ->select('id', 'state_id', 'name')
            ->whereIn('state_id', $stateIds)
            ->orderBy('id')
            ->get()
            ->each(function ($lga) use (&$lgaMap) {
                $lgaMap[(int) $lga->state_id][$this->normalize($lga->name)] = (int) $lga->id;
            });

        return $lgaMap;
    }

    private function stateKey(string $stateName): string
    {
        $key = $this->normalize($stateName);

        // The source JSON labels the FCT "FCT (Abuja)"; the states table stores it as "abuja".
        return match ($key) {
            'fct', 'fct abuja', 'federal capital territory' => 'abuja',
            default => $key,
        };
    }

    private function lgaKey(string $lgaName): string
    {
        $key = $this->normalize($lgaName);

        // The names used in the source JSON differ from the already-seeded
        // `lgas` table in spelling/punctuation for these LGAs. Each entry maps a
        // normalized JSON name to the normalized name stored in the database.
        return match ($key) {
            'amac', 'abuja municipal area council' => 'abuja municipal',
            'yenegoa' => 'yenagoa',
            'kogi' => 'koton karfe',
            'nasarawa egon' => 'nasarawa eggon',
            'edati' => 'edatti',
            'barkin ladi' => 'barikin ladi',
            'yamaltu deba' => 'yalmaltu deba',
            'calabar municipal' => 'calabar municipality',
            'uhunmwonde' => 'uhunmwode',
            'kiri kasama' => 'kirika samma',
            'dambatta' => 'danbata',
            'dawakin tofa' => 'dawaki tofa',
            'dawakin kudu' => 'dawaki kudu',
            'garun mallam' => 'garun malam',
            'aleiro' => 'aliero',
            'arewa dandi' => 'arewa',
            'wamako' => 'wamakko',
            'birnin magaji kiyaw' => 'birnin magaji',
            'shomolu' => 'somolu',
            'ifako ijaiye' => 'ifako ijaye',
            'ogun waterside' => 'ogun water side',
            'egbado north yewa north' => 'yewa egbado north',
            'egbado south yewa south' => 'yewa egbado south',
            'ile oluji okeigbo' => 'ileoluji okeigbo',
            'atakunmosa east' => 'atakumosa east',
            'atakunmosa west' => 'atakumosa west',
            'ogbomosho north' => 'ogbomoso north',
            'ogbomosho south' => 'ogbomoso south',
            'oorelope' => 'orelope',
            default => $key,
        };
    }

    /**
     * Lowercase and collapse every run of non-alphanumeric characters to a
     * single space so that "Katsina-Ala", "Katsina/Ala" and "katsina-ala" all
     * resolve to the same key.
     */
    private function normalize(string $name): string
    {
        $name = strtolower(trim($name));
        $name = preg_replace('/[^a-z0-9]+/', ' ', $name);

        return trim(preg_replace('/\s+/', ' ', (string) $name));
    }

    private function reportCoverage(): void
    {
        $expected = [
            self::ELECTION_SENATE => 109,
            self::ELECTION_HOUSE_OF_REPS => 360,
        ];

        foreach ($expected as $electionId => $target) {
            $actual = DB::table('constituencies')->where('election_id', $electionId)->count();
            $label = $electionId === self::ELECTION_SENATE ? 'Senatorial Districts' : 'Federal Constituencies';

            if ($actual < $target) {
                $this->command->warn(sprintf(
                    '%s: %d of %d (short by %d — South East zone data is not present in the source JSON).',
                    $label,
                    $actual,
                    $target,
                    $target - $actual
                ));
            } else {
                $this->command->info(sprintf('%s: %d of %d.', $label, $actual, $target));
            }
        }
    }
}
