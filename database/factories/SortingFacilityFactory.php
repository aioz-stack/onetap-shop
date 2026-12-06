<?php

namespace Database\Factories;

use App\Models\SortingFacility;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SortingFacility>
 */
class SortingFacilityFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Tuguegarao Sorting Facility '.Str::upper(Str::random(3)),
            'code' => 'HUB-'.Str::upper(Str::random(5)),
            'phone' => '0788441234',
            'street' => 'Maharlika Highway',
            'barangay' => 'Carig Sur',
            'city' => 'Tuguegarao City',
            'province' => 'Cagayan Valley',
            'is_active' => true,
        ];
    }
}
