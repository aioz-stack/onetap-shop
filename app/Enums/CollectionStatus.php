<?php

namespace App\Enums;

enum CollectionStatus: string
{
    use HasLabel;

    case Collected = 'collected';
    // Counted and confirmed by the rider's logistics partner.
    case Remitted = 'remitted';
    case Discrepancy = 'discrepancy';
    // Counted and confirmed by a marketplace administrator: the cash is settled.
    case RemittedToAdmin = 'remitted_to_admin';

    public function label(): string
    {
        return match ($this) {
            self::Collected => 'Collected by Rider',
            self::Remitted => 'Remitted to Logistics',
            self::RemittedToAdmin => 'Remitted to Admin',
            self::Discrepancy => 'Discrepancy',
        };
    }
}
