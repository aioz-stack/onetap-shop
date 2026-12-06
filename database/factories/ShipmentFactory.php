<?php

namespace Database\Factories;

use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\LogisticsPartner;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\SortingFacility;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Shipment>
 */
class ShipmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tracking_number' => 'OTX'.Str::upper(Str::random(10)),
            'waybill_token' => Str::random(40),
            'seller_order_id' => SellerOrder::factory()->status(SellerOrderStatus::ReadyForPickup),
            'logistics_partner_id' => LogisticsPartner::factory(),
            'status' => ShipmentStatus::PendingPickup,
            'pickup_address' => ['city' => 'Quezon City', 'barangay' => 'Bagong Pag-asa', 'street' => '45 Rizal Ave.'],
            'dropoff_address' => ['city' => 'Quezon City', 'barangay' => 'Bagong Pag-asa', 'street' => '12 Mabini St.'],
            'cod_amount' => '359.00', // 300.00 products + 59.00 rider fee (the admin fee is the seller's)
            'delivery_fee' => '59.00',
        ];
    }

    public function status(ShipmentStatus $status): static
    {
        return $this->state(['status' => $status]);
    }

    /**
     * A parcel routed through a sorting facility, still with the seller.
     */
    public function viaHub(?SortingFacility $facility = null): static
    {
        return $this->state(fn () => [
            'flow' => ShipmentStatus::FLOW_HUB,
            'logistics_partner_id' => null,
            'sorting_facility_id' => $facility?->id ?? SortingFacility::factory(),
        ])->afterCreating(function (Shipment $shipment) {
            if (! $shipment->custodian_type) {
                $shop = $shipment->sellerOrder->shop;
                $shipment->forceFill(['custodian_type' => $shop->getMorphClass(), 'custodian_id' => $shop->id])->save();
            }
        });
    }
}
