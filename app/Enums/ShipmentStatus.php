<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum ShipmentStatus: string
{
    use HasLabel;

    case PendingPickup = 'pending_pickup';
    case Assigned = 'assigned';
    case Accepted = 'accepted';
    case ArrivedAtPickup = 'arrived_at_pickup';
    case PickedUp = 'picked_up';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case FailedDelivery = 'failed_delivery';
    case CustomerUnavailable = 'customer_unavailable';
    case Rescheduled = 'rescheduled';
    case ReturnedToSeller = 'returned_to_seller';

    // Sorting-facility ("hub") flow: seller → pickup rider → facility → delivery rider → customer.
    case PickupAssigned = 'pickup_assigned';
    case ReceivedAtFacility = 'received_at_facility';
    case DeliveryAssigned = 'delivery_assigned';
    case WithDeliveryRider = 'with_delivery_rider';
    case DeliveryAttempted = 'delivery_attempted';
    case Refused = 'refused';
    case ReturnedToFacility = 'returned_to_facility';

    public const FLOW_DIRECT = 'direct';

    public const FLOW_HUB = 'hub';

    public function label(): string
    {
        return match ($this) {
            self::PickedUp => 'Picked Up by Rider',
            self::ReceivedAtFacility => 'Received at Sorting Facility',
            self::DeliveryAssigned => 'Waiting for Delivery Rider',
            self::WithDeliveryRider => 'Assigned to Delivery Rider',
            self::Delivered => 'Successfully Delivered',
            self::Refused => 'Refused by Customer',
            self::ReturnedToFacility => 'Returned to Sorting Facility',
            default => Str::headline($this->value),
        };
    }

    /**
     * Every change goes through ShipmentStatusService, which enforces the map of the shipment's flow.
     *
     * @return list<self>
     */
    public function allowedTransitions(string $flow = self::FLOW_DIRECT): array
    {
        if ($flow === self::FLOW_HUB) {
            return $this->hubTransitions();
        }

        return match ($this) {
            self::PendingPickup => [self::Assigned],
            self::Assigned => [self::Accepted, self::PendingPickup],
            self::Accepted => [self::ArrivedAtPickup, self::PendingPickup],
            self::ArrivedAtPickup => [self::PickedUp, self::PendingPickup],
            self::PickedUp => [self::InTransit],
            self::InTransit => [self::OutForDelivery],
            self::OutForDelivery => [self::Delivered, self::FailedDelivery, self::CustomerUnavailable],
            self::FailedDelivery, self::CustomerUnavailable => [self::Rescheduled, self::ReturnedToSeller],
            self::Rescheduled => [self::OutForDelivery, self::ReturnedToSeller],
            self::Delivered, self::ReturnedToSeller => [],
            default => [],
        };
    }

    /**
     * Custody handovers (picked up, received at facility, with delivery rider, returned to facility) only happen through a QR scan.
     *
     * @return list<self>
     */
    private function hubTransitions(): array
    {
        return match ($this) {
            self::PendingPickup => [self::PickupAssigned],
            self::PickupAssigned => [self::PickedUp, self::PendingPickup],
            self::PickedUp => [self::ReceivedAtFacility],
            self::ReceivedAtFacility => [self::DeliveryAssigned, self::ReturnedToSeller],
            self::DeliveryAssigned => [self::WithDeliveryRider, self::ReceivedAtFacility],
            self::WithDeliveryRider => [self::OutForDelivery, self::ReturnedToFacility],
            self::OutForDelivery => [self::Delivered, self::DeliveryAttempted, self::CustomerUnavailable, self::Refused, self::FailedDelivery],
            self::DeliveryAttempted, self::CustomerUnavailable => [self::OutForDelivery, self::ReturnedToFacility],
            self::FailedDelivery, self::Refused => [self::ReturnedToFacility],
            self::ReturnedToFacility => [self::DeliveryAssigned, self::ReturnedToSeller],
            default => [],
        };
    }

    public function canTransitionTo(self $next, string $flow = self::FLOW_DIRECT): bool
    {
        return in_array($next, $this->allowedTransitions($flow), true);
    }

    /**
     * Statuses reached only by scanning the waybill QR code (a change of custody).
     */
    public function isCustodyHandover(): bool
    {
        return in_array($this, [self::PickedUp, self::ReceivedAtFacility, self::WithDeliveryRider, self::ReturnedToFacility], true);
    }

    /**
     * Still at the shop: the parcel has not been collected yet.
     */
    public function isBeforePickup(): bool
    {
        return in_array($this, [self::PendingPickup, self::Assigned, self::Accepted, self::ArrivedAtPickup, self::PickupAssigned], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::ReturnedToSeller], true);
    }

    /**
     * Shipment-management tabs for the logistics panel. A `flow` limits the tab to one flow
     * (a picked-up hub parcel is at the sorting facility, not in transit). Apply with Shipment::inTab().
     *
     * @return array<string, array{label: string, statuses: list<self>, flow?: string}>
     */
    public static function tabs(): array
    {
        return [
            'incoming' => ['label' => 'Pickup requests', 'statuses' => [self::PendingPickup]],
            'assigned' => ['label' => 'Assigned', 'statuses' => [self::Assigned, self::Accepted, self::ArrivedAtPickup, self::PickupAssigned]],
            'in_transit' => ['label' => 'In transit', 'statuses' => [self::PickedUp, self::InTransit], 'flow' => self::FLOW_DIRECT],
            'sorting_facility' => ['label' => 'Sorting Facility', 'statuses' => [self::PickedUp, self::ReceivedAtFacility, self::DeliveryAssigned, self::ReturnedToFacility], 'flow' => self::FLOW_HUB],
            'out_for_delivery' => ['label' => 'Out for delivery', 'statuses' => [self::WithDeliveryRider, self::OutForDelivery, self::Rescheduled]],
            'delivered' => ['label' => 'Delivered', 'statuses' => [self::Delivered]],
            'failed' => ['label' => 'Failed', 'statuses' => [self::FailedDelivery, self::CustomerUnavailable, self::DeliveryAttempted, self::Refused]],
            'returned' => ['label' => 'Returned', 'statuses' => [self::ReturnedToSeller]],
        ];
    }
}
