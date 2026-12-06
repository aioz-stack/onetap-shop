<?php

namespace App\Support;

use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\SortingFacility;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * The tracking stage every panel shows for an order or parcel:
 *
 *   To Ship → Sorting Facility → Out for Delivery → Successfully Delivered
 *
 * It is derived only from the stored order status and the parcel's shipment status, which change
 * only through QR custody scans (CustodyService) and rider delivery steps, so it can never drift
 * from the custody record. Parcels on the older direct flow skip the Sorting Facility stage.
 */
class OrderTracking
{
    public const TO_SHIP = 'to_ship';

    public const SORTING_FACILITY = 'sorting_facility';

    public const OUT_FOR_DELIVERY = 'out_for_delivery';

    public const DELIVERED = 'delivered';

    public const LABELS = [
        self::TO_SHIP => 'To Ship',
        self::SORTING_FACILITY => 'Sorting Facility',
        self::OUT_FOR_DELIVERY => 'Out for Delivery',
        self::DELIVERED => 'Successfully Delivered',
    ];

    /** Hub-flow parcel statuses that mean the parcel is going to, or is at, the sorting facility. */
    public const SORTING_STATUSES = [
        ShipmentStatus::PickedUp,
        ShipmentStatus::ReceivedAtFacility,
        ShipmentStatus::DeliveryAssigned,
        ShipmentStatus::ReturnedToFacility,
    ];

    /** Parcel statuses before any rider has collected it. */
    public const TO_SHIP_STATUSES = [
        ShipmentStatus::PendingPickup,
        ShipmentStatus::PickupAssigned,
        ShipmentStatus::Assigned,
        ShipmentStatus::Accepted,
        ShipmentStatus::ArrivedAtPickup,
    ];

    /** What the customer and staff read under each sorting-facility status. */
    private const DETAILS = [
        'pickup_assigned' => 'A rider is on the way to collect the parcel from the seller.',
        'picked_up_hub' => 'Picked up from the seller. On the way to the sorting facility.',
        'received_at_facility' => 'Received and scanned in at the sorting facility.',
        'delivery_assigned' => 'Sorted. Waiting for the delivery rider to collect it.',
        'returned_to_facility' => 'Back at the sorting facility after a delivery attempt.',
        'with_delivery_rider' => 'Left the sorting facility with the delivery rider.',
        'out_for_delivery' => 'The rider is on the way to the customer.',
        'delivery_attempted' => 'Delivery was attempted. The rider will try again.',
        'customer_unavailable' => 'The customer was not available. The rider will try again.',
        'failed_delivery' => 'Delivery failed. The parcel is going back to the sorting facility.',
        'refused' => 'The customer refused the parcel. It is going back to the sorting facility.',
    ];

    /**
     * The parcel's stage from its shipment status, or null when it is off the normal flow (returned to the seller).
     */
    public static function stageOfShipment(Shipment $shipment): ?string
    {
        $status = $shipment->status;

        return match (true) {
            in_array($status, self::TO_SHIP_STATUSES, true) => self::TO_SHIP,
            $shipment->isHubFlow() && in_array($status, self::SORTING_STATUSES, true) => self::SORTING_FACILITY,
            $status === ShipmentStatus::Delivered => self::DELIVERED,
            $status === ShipmentStatus::ReturnedToSeller => null,
            default => self::OUT_FOR_DELIVERY,
        };
    }

    /**
     * The order's stage, or null when it is unpaid, cancelled or in a return.
     */
    public static function stageOfOrder(SellerOrder $order): ?string
    {
        return match ($order->status) {
            SellerOrderStatus::Pending, SellerOrderStatus::Processing, SellerOrderStatus::ReadyForPickup => self::TO_SHIP,
            SellerOrderStatus::Delivered, SellerOrderStatus::Completed => self::DELIVERED,
            SellerOrderStatus::Shipping => $order->shipment ? (self::stageOfShipment($order->shipment) ?? self::OUT_FOR_DELIVERY) : self::OUT_FOR_DELIVERY,
            default => null,
        };
    }

    /**
     * Everything a page needs to draw the tracker for an order: the stage, a one-line detail and the steps.
     *
     * @return array{stage: string|null, label: string, detail: string|null, steps: list<array{key: string, label: string}>, index: int}
     */
    public static function forOrder(SellerOrder $order): array
    {
        $stage = self::stageOfOrder($order);
        $shipment = $order->shipment;
        $hub = $shipment ? $shipment->isHubFlow() : self::hubActive();
        $steps = self::steps($hub);

        return [
            'stage' => $stage,
            'label' => $stage ? self::LABELS[$stage] : $order->status->label(),
            'detail' => self::detail($order, $shipment),
            'steps' => $steps,
            'index' => $stage ? (int) array_search($stage, array_column($steps, 'key'), true) : -1,
        ];
    }

    /**
     * The tracker for a parcel on its own (rider, logistics and facility pages).
     *
     * @return array{stage: string|null, label: string, detail: string|null}
     */
    public static function forShipment(Shipment $shipment): array
    {
        $stage = self::stageOfShipment($shipment);

        return [
            'stage' => $stage,
            'label' => $stage ? self::LABELS[$stage] : $shipment->status->label(),
            'detail' => self::shipmentDetail($shipment),
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public static function steps(bool $hub = true): array
    {
        $keys = $hub ? [self::TO_SHIP, self::SORTING_FACILITY, self::OUT_FOR_DELIVERY, self::DELIVERED] : [self::TO_SHIP, self::OUT_FOR_DELIVERY, self::DELIVERED];

        return array_map(fn ($key) => ['key' => $key, 'label' => self::LABELS[$key]], $keys);
    }

    /**
     * Limit a seller-order query to one stage (used by the order tabs and dashboard counts).
     *
     * @param  Builder<SellerOrder>  $query
     * @return Builder<SellerOrder>
     */
    public static function whereOrderStage(Builder $query, string $stage): Builder
    {
        $sorting = fn ($shipments) => $shipments->where('flow', ShipmentStatus::FLOW_HUB)->whereIn('status', self::SORTING_STATUSES);

        return match ($stage) {
            self::TO_SHIP => $query->whereIn('status', [SellerOrderStatus::Pending, SellerOrderStatus::Processing, SellerOrderStatus::ReadyForPickup]),
            self::SORTING_FACILITY => $query->where('status', SellerOrderStatus::Shipping)->whereHas('shipment', $sorting),
            self::OUT_FOR_DELIVERY => $query->where('status', SellerOrderStatus::Shipping)->whereDoesntHave('shipment', $sorting),
            self::DELIVERED => $query->whereIn('status', [SellerOrderStatus::Delivered, SellerOrderStatus::Completed]),
            default => $query,
        };
    }

    /**
     * Limit a shipment query to one stage.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public static function whereShipmentStage(Builder $query, string $stage): Builder
    {
        return match ($stage) {
            self::TO_SHIP => $query->whereIn('status', self::TO_SHIP_STATUSES),
            self::SORTING_FACILITY => $query->where('flow', ShipmentStatus::FLOW_HUB)->whereIn('status', self::SORTING_STATUSES),
            self::OUT_FOR_DELIVERY => $query->whereNotIn('status', [...self::TO_SHIP_STATUSES, ShipmentStatus::Delivered, ShipmentStatus::ReturnedToSeller])
                ->where(fn ($inner) => $inner->where('flow', '!=', ShipmentStatus::FLOW_HUB)->orWhereNotIn('status', self::SORTING_STATUSES)),
            self::DELIVERED => $query->where('status', ShipmentStatus::Delivered),
            default => $query,
        };
    }

    /**
     * How many orders are at each stage.
     *
     * @param  callable(): Builder<SellerOrder>  $orders  a fresh, already-scoped query each call
     * @return array<string, int>
     */
    public static function orderCounts(callable $orders): array
    {
        return collect(array_keys(self::LABELS))->mapWithKeys(fn ($stage) => [$stage => self::whereOrderStage($orders(), $stage)->count()])->all();
    }

    /**
     * How many parcels are at each stage.
     *
     * @param  callable(): Builder<Shipment>  $shipments
     * @return array<string, int>
     */
    public static function shipmentCounts(callable $shipments): array
    {
        return collect(array_keys(self::LABELS))->mapWithKeys(fn ($stage) => [$stage => self::whereShipmentStage($shipments(), $stage)->count()])->all();
    }

    private static function detail(SellerOrder $order, ?Shipment $shipment): ?string
    {
        return match ($order->status) {
            SellerOrderStatus::Pending => 'Waiting for the seller to accept the order.',
            SellerOrderStatus::Processing => 'The seller is preparing the order.',
            SellerOrderStatus::ReadyForPickup => $shipment ? self::shipmentDetail($shipment) : 'Packed and waiting for pickup.',
            SellerOrderStatus::Shipping => $shipment ? self::shipmentDetail($shipment) : null,
            SellerOrderStatus::Delivered => 'Delivered and paid. Confirm receipt if everything is in order.',
            SellerOrderStatus::Completed => 'Delivered and confirmed.',
            default => null,
        };
    }

    private static function shipmentDetail(Shipment $shipment): ?string
    {
        $key = $shipment->status === ShipmentStatus::PickedUp && $shipment->isHubFlow() ? 'picked_up_hub' : $shipment->status->value;

        return self::DETAILS[$key] ?? match ($shipment->status) {
            ShipmentStatus::PendingPickup => 'Packed and waiting for a pickup rider.',
            ShipmentStatus::Delivered => 'Delivered to the customer.',
            ShipmentStatus::ReturnedToSeller => 'Returned to the seller.',
            default => $shipment->status->label().'.',
        };
    }

    /**
     * Whether new parcels go through a sorting facility (for orders that have no parcel yet). Once per request.
     */
    private static function hubActive(): bool
    {
        return once(fn () => SortingFacility::primary() !== null);
    }
}
