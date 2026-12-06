<?php

namespace App\Support;

use App\Models\Shipment;

/**
 * Everything printed on a parcel's waybill label. The QR payload is the parcel's one custody identifier.
 */
class Waybill
{
    /**
     * @return array<string, mixed>
     */
    public static function data(Shipment $shipment): array
    {
        $shipment->loadMissing(['sellerOrder.order', 'sellerOrder.items', 'sortingFacility']);
        $order = $shipment->sellerOrder;

        return [
            'qr' => $shipment->qrPayload(),
            'tracking_number' => $shipment->tracking_number,
            'order_number' => $order?->order?->order_number,
            'reference' => $order?->reference,
            'status' => $shipment->status->value,
            'status_label' => $shipment->status->label(),
            'flow' => $shipment->flow,
            'pickup' => $shipment->pickup_address,
            'dropoff' => $shipment->dropoff_address,
            'cod_amount' => $shipment->cod_amount,
            'items' => $order?->items->map(fn ($item) => ['name' => $item->product_name, 'variation' => $item->variation_label, 'quantity' => $item->quantity])->values() ?? [],
            'notes' => $order?->order?->notes,
            'facility' => $shipment->sortingFacility ? ['name' => $shipment->sortingFacility->name, 'code' => $shipment->sortingFacility->code] : null,
            'created_at' => $shipment->created_at?->toIso8601String(),
        ];
    }
}
