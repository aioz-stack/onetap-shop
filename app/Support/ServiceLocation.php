<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * The only place Onetap delivers to: the barangays of Tuguegarao City.
 *
 * Every address form (registration, the customer address book, shop pickup addresses) and the API
 * read these values. Region, province and city are fixed: whatever a client sends for them is replaced
 * by the values below, and the barangay must be one of the 49 listed here.
 */
class ServiceLocation
{
    public const REGION = 'Region II (Cagayan Valley)';

    public const PROVINCE = 'Cagayan Valley';

    public const CITY = 'Tuguegarao City';

    /**
     * The 49 barangays of Tuguegarao City.
     */
    public const BARANGAYS = [
        'Annafunan East', 'Annafunan West', 'Atulayan Norte', 'Atulayan Sur', 'Bagay', 'Buntun', 'Caggay', 'Capatan', 'Carig',
        'Caritan Centro', 'Caritan Norte', 'Caritan Sur', 'Cataggaman Nuevo', 'Cataggaman Pardo', 'Cataggaman Viejo',
        'Centro 1', 'Centro 2', 'Centro 3', 'Centro 4', 'Centro 5', 'Centro 6', 'Centro 7', 'Centro 8', 'Centro 9', 'Centro 10', 'Centro 11', 'Centro 12',
        'Dadda', 'Gosi Norte', 'Gosi Sur', 'Larion Alto', 'Larion Bajo', 'Leonarda', 'Libag Norte', 'Libag Sur', 'Linao East', 'Linao Norte', 'Linao West',
        'Namabbalan Norte', 'Namabbalan Sur', 'Pallua Norte', 'Pallua Sur', 'Pengue', 'Reyes', 'San Gabriel', 'Tagga', 'Tanza', 'Ugac Norte', 'Ugac Sur',
    ];

    /**
     * The fixed part of every address, keyed with an optional column prefix (e.g. "pickup_").
     *
     * @return array<string, string>
     */
    public static function fixed(string $prefix = ''): array
    {
        return [
            "{$prefix}region" => self::REGION,
            "{$prefix}province" => self::PROVINCE,
            "{$prefix}city" => self::CITY,
        ];
    }

    /**
     * Validation rules for the location fields. Pair with fixed() in prepareForValidation so the fixed values always win.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            "{$prefix}region" => ['required', 'string', Rule::in([self::REGION])],
            "{$prefix}province" => ['required', 'string', Rule::in([self::PROVINCE])],
            "{$prefix}city" => ['required', 'string', Rule::in([self::CITY])],
            "{$prefix}barangay" => ['required', 'string', Rule::in(self::BARANGAYS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(string $prefix = ''): array
    {
        return [
            "{$prefix}barangay.required" => 'Select your barangay.',
            "{$prefix}barangay.in" => 'Select a barangay of Tuguegarao City from the list.',
        ];
    }

    /**
     * What the web pages and mobile apps need to draw the address fields.
     *
     * @return array{region: string, province: string, city: string, barangays: list<string>}
     */
    public static function toArray(): array
    {
        return ['region' => self::REGION, 'province' => self::PROVINCE, 'city' => self::CITY, 'barangays' => self::BARANGAYS];
    }
}
