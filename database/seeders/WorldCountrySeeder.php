<?php

namespace Database\Seeders;

use App\Models\Location\Country;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorldCountrySeeder extends Seeder
{
    public function run(): void
    {
        $countries = require database_path('seeders/data/countries.php');

        DB::transaction(function () use ($countries): void {
            foreach ($countries as $country) {
                $countryRecord = Country::query()->firstOrCreate(
                    ['iso2' => $country['iso2']],
                    [
                        'name' => $country['name'],
                        'iso3' => $country['iso3'],
                        'currency' => $country['currency'],
                        'phone_code' => $country['phone_code'],
                        'flag' => 'flags/' . strtolower($country['iso2']) . '.svg',
                        'uuid' => (string) Str::uuid(),
                    ],
                );

                // Fill the path for records seeded earlier without a flag,
                // while preserving existing local flag assets such as TZ and KE.
                if (blank($countryRecord->flag)) {
                    $countryRecord->forceFill([
                        'flag' => 'flags/' . strtolower($country['iso2']) . '.svg',
                    ])->save();
                }
            }
        });
    }
}
