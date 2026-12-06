<?php

namespace App\Notifications;

use App\Models\DeliveryAssignment;
use App\Models\Shipment;
use App\Notifications\Concerns\PushesToDevices;
use Illuminate\Notifications\Notification;

class DeliveryAssigned extends Notification
{
    use PushesToDevices;

    public function __construct(public DeliveryAssignment $assignment) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->withPush(['database'], $notifiable);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $shipment = $this->assignment->shipment;
        $pickup = $shipment->pickup_address['name'] ?? 'the shop';
        $cod = '₱'.number_format((float) $shipment->cod_amount, 2);

        if ($shipment->isHubFlow() && $this->assignment->type->value === 'pickup') {
            return $this->pickupDetails($shipment);
        }

        if ($shipment->isHubFlow()) {
            $facility = $shipment->sortingFacility?->name ?? 'the sorting facility';
            $pickupJob = $this->assignment->type->value === 'pickup';

            return [
                'title' => $pickupJob ? 'New pickup assigned' : 'New delivery assigned',
                'body' => $pickupJob
                    ? "Collect {$shipment->tracking_number} at {$pickup} (".($shipment->pickup_address['barangay'] ?? '')."), scan its waybill, and bring it to {$facility}."
                    : "Collect {$shipment->tracking_number} at {$facility}, scan its waybill, and deliver to ".($shipment->dropoff_address['barangay'] ?? 'the customer').". Collect {$cod}.",
                'url' => "/rider/deliveries/{$shipment->id}",
                'assignment_id' => $this->assignment->id,
            ];
        }

        return [
            'title' => 'New delivery assigned',
            'body' => "Pick up {$shipment->tracking_number} at {$pickup}. Collect {$cod} on delivery.",
            'url' => "/rider/deliveries/{$shipment->id}",
            'assignment_id' => $this->assignment->id,
        ];
    }

    /**
     * Everything the rider needs for a sorting-facility pickup: order and tracking number, seller and
     * contact, full pickup address, what the parcel holds, and what to do there.
     *
     * @return array<string, mixed>
     */
    private function pickupDetails(Shipment $shipment): array
    {
        $shipment->loadMissing(['sellerOrder:id,reference,shop_id', 'sellerOrder.shop:id,name,pickup_phone', 'items.orderItem:id,product_name,variation_label', 'sortingFacility:id,name']);
        $address = $shipment->pickup_address ?? [];
        $seller = $address['name'] ?? $shipment->sellerOrder?->shop?->name ?? 'the seller';
        $phone = $address['phone'] ?? $shipment->sellerOrder?->shop?->pickup_phone;
        $fullAddress = collect([$address['street'] ?? null, $address['barangay'] ?? null, $address['city'] ?? null, $address['province'] ?? null])->filter()->implode(', ');
        $items = $shipment->items->map(fn ($item) => "{$item->quantity}× ".($item->orderItem?->product_name ?? 'Item').($item->orderItem && $item->orderItem->variation_label !== 'Default' ? " ({$item->orderItem->variation_label})" : ''))->values()->all();
        $facility = $shipment->sortingFacility?->name ?? 'the sorting facility';
        $instructions = "Collect the parcel from {$seller}, check it matches the items listed, scan the waybill QR code to confirm the pickup, then bring it to {$facility}.";
        $reference = $shipment->sellerOrder?->reference;

        return [
            'title' => 'New pickup assigned',
            'body' => "Order {$reference} · {$shipment->tracking_number}. Pick up at {$seller}".($phone ? " ({$phone})" : '').": {$fullAddress}. Parcel: ".(implode(', ', $items) ?: 'see the job').". {$instructions}",
            'url' => "/rider/deliveries/{$shipment->id}",
            'assignment_id' => $this->assignment->id,
            'order_reference' => $reference,
            'tracking_number' => $shipment->tracking_number,
            'seller' => ['name' => $seller, 'phone' => $phone],
            'pickup_address' => $fullAddress,
            'parcel' => ['items' => $items, 'cod_amount' => $shipment->cod_amount],
            'instructions' => $instructions,
        ];
    }
}
