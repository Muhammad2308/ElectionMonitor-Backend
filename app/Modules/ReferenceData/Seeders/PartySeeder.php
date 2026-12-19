<?php

namespace App\Modules\ReferenceData\Seeders;

use App\Modules\ReferenceData\Models\Party;
use Illuminate\Database\Seeder;

class PartySeeder extends Seeder
{
    public function run(): void
    {
        $parties = [
            ['short_code' => 'ADC', 'name' => 'African Democratic Congress'],
            ['short_code' => 'APC', 'name' => 'All Progressives Congress'],
            ['short_code' => 'PDP', 'name' => 'Peoples Democratic Party'],
            ['short_code' => 'NDC', 'name' => 'National Democratic Congress'],
        ];

        foreach ($parties as $party) {
            Party::query()->updateOrCreate(
                ['short_code' => $party['short_code']],
                ['name' => $party['name'], 'is_active' => true],
            );
        }
    }
}
