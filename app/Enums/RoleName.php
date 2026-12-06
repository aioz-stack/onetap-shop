<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum RoleName: string
{
    use HasLabel;

    case Admin = 'admin';
    case Customer = 'customer';
    case Seller = 'seller';
    case Logistics = 'logistics';
    case Rider = 'rider';
    case Hub = 'hub';

    public function label(): string
    {
        return $this === self::Hub ? 'Sorting Facility' : Str::headline($this->value);
    }
}
