<?php

namespace App\Support;

use App\Enums\AssignmentStatus;
use App\Enums\ShipmentStatus;
use App\Models\DeliveryAssignment;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Services\Logistics\DeliveryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * How a rider's jobs are listed and shown, shared by the rider web app and the rider API.
 */
class RiderJobs
{
    public const OPEN = [AssignmentStatus::Assigned, AssignmentStatus::Accepted];

    /**
     * The rider's assignments, newest first, with what the list needs.
     *
     * @return Builder<DeliveryAssignment>
     */
    public static function query(RiderProfile $rider): Builder
    {
        return DeliveryAssignment::query()
            ->where('rider_profile_id', $rider->id)
            ->with(['shipment.sellerOrder:id,order_id,reference,shop_id,items_subtotal,admin_fee_rate,admin_fee,shipping_fee,discount,total', 'shipment.sellerOrder.shop:id,name']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(DeliveryAssignment $job): array
    {
        $shipment = $job->shipment;
        $dropoff = $shipment->dropoff_address ?? [];

        return [
            'id' => $shipment->id,
            'assignment_id' => $job->id,
            'tracking_number' => $shipment->tracking_number,
            'status' => $shipment->status->value,
            'tracking' => $shipment->tracking(),
            'job_status' => $job->status->value,
            'job_type' => $job->type->value,
            'open' => in_array($job->status, self::OPEN, true),
            'shop' => $shipment->sellerOrder?->shop?->name ?? ($shipment->pickup_address['name'] ?? null),
            'pickup_area' => self::area($shipment->pickup_address ?? []),
            'recipient' => $dropoff['recipient_name'] ?? null,
            'dropoff_area' => self::area($dropoff),
            'cod_amount' => $shipment->cod_amount,
            'attempts' => $shipment->attempts,
            'scheduled_at' => $shipment->scheduled_at?->toIso8601String(),
            'assigned_at' => $job->created_at?->toIso8601String(),
            'updated_at' => $shipment->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  string  $photoUrl  where the rider's client can load the proof photo
     * @return array<string, mixed>
     */
    public static function detail(DeliveryAssignment $job, string $photoUrl): array
    {
        $shipment = $job->shipment->load(['items.orderItem:id,product_name,variation_label', 'statusHistories', 'proof', 'collection']);
        $open = in_array($job->status, self::OPEN, true);

        return self::row($job) + [
            // What the COD amount is made of, so the rider can explain it to the customer.
            'pricing' => $shipment->sellerOrder?->pricing(),
            'pickup_address' => $shipment->pickup_address,
            'dropoff_address' => $shipment->dropoff_address,
            'items' => $shipment->items->map(fn ($item) => ['name' => $item->orderItem?->product_name, 'variation' => $item->orderItem?->variation_label, 'quantity' => $item->quantity])->values(),
            'history' => $shipment->statusHistories->sortByDesc('id')->values()->map(fn ($history) => [
                'id' => $history->id,
                'to' => $history->to_status,
                'note' => $history->note,
                'created_at' => $history->created_at?->toIso8601String(),
            ]),
            'proof' => $shipment->proof ? [
                'recipient_name' => $shipment->proof->recipient_name,
                'recipient_relation' => $shipment->proof->recipient_relation,
                'delivered_at' => $shipment->proof->delivered_at?->toIso8601String(),
                'has_location' => $shipment->proof->lat !== null,
                'photo_url' => $photoUrl,
            ] : null,
            'collection' => $shipment->collection ? [
                'amount_due' => $shipment->collection->amount_due,
                'amount_collected' => $shipment->collection->amount_collected,
                'status' => $shipment->collection->status->value,
            ] : null,
            'next_steps' => $open ? DeliveryService::nextSteps($shipment) : [],
            'can_decline' => $open && ($shipment->isHubFlow()
                ? $job->status === AssignmentStatus::Assigned && in_array($shipment->status, [ShipmentStatus::PickupAssigned, ShipmentStatus::DeliveryAssigned], true)
                : $shipment->status === ShipmentStatus::Assigned),
            // Hub pickups: the rider cannot drop the job, only tell the logistics admin they cannot make it.
            'decline_mode' => $shipment->isHubFlow() && $shipment->status === ShipmentStatus::PickupAssigned ? 'report' : 'decline',
            'flow' => $shipment->flow,
            'notes' => $shipment->sellerOrder?->order()->value('notes'),
            // What the rider must do next when the step is a QR scan rather than a button.
            'scan_hint' => $open && $shipment->isHubFlow() ? match (true) {
                $shipment->status === ShipmentStatus::PickupAssigned => 'Go to the seller, check the parcel, and scan its waybill to collect it.',
                $shipment->status === ShipmentStatus::PickedUp && $job->type->value === 'pickup' => 'Bring the parcel to '.($shipment->sortingFacility?->name ?? 'the sorting facility').'. Staff will scan it in.',
                $shipment->status === ShipmentStatus::DeliveryAssigned => 'Collect the parcel at '.($shipment->sortingFacility?->name ?? 'the sorting facility').' and scan its waybill.',
                in_array($shipment->status, [ShipmentStatus::FailedDelivery, ShipmentStatus::Refused], true) => 'Bring the parcel back to the sorting facility. Staff will scan it in.',
                in_array($shipment->status, [ShipmentStatus::DeliveryAttempted, ShipmentStatus::CustomerUnavailable], true) => 'Try again, or bring it back to the sorting facility if it cannot be delivered.',
                default => null,
            } : null,
        ];
    }

    /**
     * The rider's most recent job on a shipment (open or finished), or 404 for anyone else's parcel.
     */
    public static function find(RiderProfile $rider, Shipment $shipment): DeliveryAssignment
    {
        $job = self::query($rider)
            ->where('shipment_id', $shipment->id)
            ->orderByRaw('case when status in (?, ?) then 0 else 1 end', [AssignmentStatus::Assigned->value, AssignmentStatus::Accepted->value])
            ->latest('id')
            ->first();

        abort_unless($job, 404);

        return $job;
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private static function area(array $address): string
    {
        return collect([$address['barangay'] ?? null, $address['city'] ?? null])->filter()->implode(', ');
    }
}
