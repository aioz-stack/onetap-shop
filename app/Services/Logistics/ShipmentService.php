<?php

namespace App\Services\Logistics;

use App\Enums\PaymentMethod;
use App\Enums\ShipmentStatus;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\SortingFacility;
use App\Models\User;
use App\Services\Administration\AuditLogger;
use App\Services\Communication\Notifier;
use App\Services\Ordering\ShippingFeeService;
use Illuminate\Support\Str;

/**
 * Creates the parcel for a seller order once the shop has packed it.
 * The covering logistics partner is chosen from the customer's address; with no coverage
 * the shipment stays unassigned until an administrator routes it.
 */
class ShipmentService
{
    public function __construct(private ShippingFeeService $shipping) {}

    public function createFor(SellerOrder $order, ?User $actor = null): Shipment
    {
        $order->loadMissing(['shop', 'items', 'order.address', 'shipment']);

        if ($order->shipment) {
            return $order->shipment;
        }

        $address = $order->order->address;
        $area = $address ? $this->shipping->bestArea($address->city, $address->barangay) : null;
        $shop = $order->shop;
        // With a sorting facility set up, every new parcel goes seller → pickup rider → facility → delivery rider.
        // The pickup request goes to the partner covering the seller's barangay, whose logistics admin
        // assigns one of their riders; the facility later chooses the delivery rider.
        $facility = SortingFacility::primary();
        $pickupArea = $facility ? $this->shipping->bestArea((string) $shop->pickup_city, $shop->pickup_barangay) : null;

        $shipment = $order->shipment()->create([
            'tracking_number' => $this->trackingNumber(),
            'waybill_token' => Str::random(40),
            'logistics_partner_id' => $facility ? null : $area?->logistics_partner_id,
            'pickup_partner_id' => $pickupArea?->logistics_partner_id,
            'sorting_facility_id' => $facility?->id,
            'flow' => $facility ? ShipmentStatus::FLOW_HUB : ShipmentStatus::FLOW_DIRECT,
            'custodian_type' => $shop->getMorphClass(),
            'custodian_id' => $shop->id,
            'status' => ShipmentStatus::PendingPickup,
            'pickup_address' => [
                'name' => $shop->name,
                'phone' => $shop->pickup_phone,
                'street' => $shop->pickup_street,
                'barangay' => $shop->pickup_barangay,
                'city' => $shop->pickup_city,
                'province' => $shop->pickup_province,
            ],
            'dropoff_address' => $address?->only(['recipient_name', 'phone', 'street', 'barangay', 'city', 'province', 'postal_code', 'lat', 'lng']) ?? [],
            'cod_amount' => $order->order->payment_method === PaymentMethod::Cod ? $order->total : '0.00',
            'delivery_fee' => $order->shipping_fee,
        ]);

        foreach ($order->items as $item) {
            $shipment->items()->create(['order_item_id' => $item->id, 'quantity' => $item->quantity]);
        }

        if ($facility) {
            $partner = $pickupArea?->logisticsPartner;
            $shipment->statusHistories()->create([
                'to_status' => ShipmentStatus::PendingPickup->value,
                'note' => "Pickup request created; waybill {$shipment->tracking_number} goes to {$facility->name}. "
                    .($partner ? "Waiting for {$partner->name} to assign a pickup rider." : 'No logistics partner covers the pickup address yet.'),
                'user_id' => $actor?->id,
            ]);
            app(AuditLogger::class)->log('parcel.pickup_requested', $shipment, null, ['pickup_partner_id' => $partner?->id, 'sorting_facility_id' => $facility->id], $actor);
            app(Notifier::class)->parcelReadyForPickup($shipment, $facility, $partner);

            if (! $partner) {
                app(Notifier::class)->shipmentUnrouted($shipment);
            }

            return $shipment;
        }

        $shipment->statusHistories()->create([
            'to_status' => ShipmentStatus::PendingPickup->value,
            'note' => $area ? "Routed to {$area->logisticsPartner->name}" : 'No partner covers this address yet; waiting for assignment',
            'user_id' => $actor?->id,
        ]);

        $area ? app(Notifier::class)->shipmentRouted($shipment, $area->logisticsPartner) : app(Notifier::class)->shipmentUnrouted($shipment);

        return $shipment;
    }

    private function trackingNumber(): string
    {
        do {
            $number = 'OTX'.now()->format('ymd').Str::upper(Str::random(7));
        } while (Shipment::query()->where('tracking_number', $number)->exists());

        return $number;
    }
}
