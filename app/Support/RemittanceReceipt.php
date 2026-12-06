<?php

namespace App\Support;

use App\Models\PartnerRemittance;
use App\Models\RiderCollection;
use App\Models\RiderRemittance;
use App\Models\User;

/**
 * Printable remittance receipts: what cash was handed over, by whom, to whom, and for which parcels.
 */
class RemittanceReceipt
{
    /**
     * @return array<string, mixed>
     */
    public static function rider(RiderRemittance $remittance): array
    {
        $remittance->loadMissing(['rider.user:id,name', 'logisticsPartner:id,name', 'collections.shipment.sellerOrder.order:id,order_number']);

        return self::base($remittance) + [
            'title' => 'Rider COD remittance',
            'from' => 'Rider · '.$remittance->rider?->user?->name,
            'to' => $remittance->logisticsPartner?->name,
            'confirmed_by' => $remittance->confirmed_by ? User::query()->whereKey($remittance->confirmed_by)->value('name') : null,
            'items' => self::items($remittance->collections),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function partner(PartnerRemittance $remittance): array
    {
        $remittance->loadMissing(['logisticsPartner:id,name', 'confirmer:id,name', 'submitter:id,name', 'collections.shipment.sellerOrder.order:id,order_number']);

        return self::base($remittance) + [
            'title' => 'Logistics COD remittance to Onetap',
            'from' => $remittance->logisticsPartner?->name.($remittance->submitter ? " (submitted by {$remittance->submitter->name})" : ''),
            'to' => 'Onetap Marketplace',
            'confirmed_by' => $remittance->confirmer?->name,
            'items' => self::items($remittance->collections),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function base(RiderRemittance|PartnerRemittance $remittance): array
    {
        return [
            'reference' => $remittance->reference,
            'date' => $remittance->remittance_date?->toDateString(),
            'expected_amount' => Money::format($remittance->expected_amount),
            'remitted_amount' => Money::format($remittance->remitted_amount),
            'discrepancy' => Money::format($remittance->discrepancy),
            'status' => $remittance->status->value,
            'submitted_at' => $remittance->created_at?->toIso8601String(),
            'confirmed_at' => $remittance->confirmed_at?->toIso8601String(),
        ];
    }

    /**
     * @param  iterable<RiderCollection>  $collections
     * @return list<array<string, mixed>>
     */
    private static function items(iterable $collections): array
    {
        return collect($collections)->map(fn (RiderCollection $collection) => [
            'id' => $collection->id,
            'tracking_number' => $collection->shipment?->tracking_number,
            'order_number' => $collection->shipment?->sellerOrder?->order?->order_number,
            'reference' => $collection->shipment?->sellerOrder?->reference,
            'amount_due' => $collection->amount_due,
            'amount_collected' => $collection->amount_collected,
            'status' => $collection->status->value,
            'collected_at' => $collection->collected_at?->toIso8601String(),
        ])->values()->all();
    }
}
