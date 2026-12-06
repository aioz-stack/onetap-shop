<?php

namespace App\Http\Controllers\Logistics;

use App\Enums\CollectionStatus;
use App\Enums\RemittanceStatus;
use App\Enums\RiderAvailability;
use App\Enums\RiderStatus;
use App\Enums\ShipmentStatus;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderCollection;
use App\Models\Shipment;
use App\Support\Money;
use App\Support\OrderTracking;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class Dashboard extends LogisticsController
{
    public function index(Request $request): Response
    {
        $partner = $this->partner($request);
        $shipments = fn () => Shipment::query()->forPartner($partner->id);
        $count = fn (array $statuses) => $shipments()->whereIn('status', $statuses)->count();
        $collections = fn () => RiderCollection::query()->whereHas('rider', fn ($riders) => $riders->where('logistics_partner_id', $partner->id));

        return Inertia::render('Logistics/Dashboard', [
            'partner' => $partner->only(['id', 'name', 'code']),
            'stats' => [
                'shipments' => $shipments()->count(),
                'pendingPickups' => $count([ShipmentStatus::PendingPickup, ShipmentStatus::Assigned, ShipmentStatus::Accepted, ShipmentStatus::ArrivedAtPickup, ShipmentStatus::PickupAssigned]),
                'unassigned' => $count([ShipmentStatus::PendingPickup]),
                'inTransit' => $shipments()->inTab(ShipmentStatus::tabs()['in_transit'])->count(),
                'sortingFacility' => $shipments()->inTab(ShipmentStatus::tabs()['sorting_facility'])->count(),
                'outForDelivery' => $count([ShipmentStatus::WithDeliveryRider, ShipmentStatus::OutForDelivery, ShipmentStatus::Rescheduled]),
                'delivered' => $count([ShipmentStatus::Delivered]),
                'deliveredToday' => $shipments()->where('status', ShipmentStatus::Delivered)->whereDate('delivered_at', today())->count(),
                'failed' => $count([ShipmentStatus::FailedDelivery, ShipmentStatus::CustomerUnavailable, ShipmentStatus::DeliveryAttempted, ShipmentStatus::Refused]),
                'riders' => $partner->riders()->count(),
                'activeRiders' => $partner->riders()->where('status', RiderStatus::Active)->where('availability', '!=', RiderAvailability::Offline)->count(),
                'pendingRiders' => $partner->riders()->where('status', RiderStatus::Pending)->count(),
                'codToday' => Money::format($collections()->whereDate('collected_at', today())->sum('amount_collected')),
                'codUnremitted' => Money::format($collections()->where('status', CollectionStatus::Collected)->sum('amount_collected')),
                'remittancesToReview' => $partner->remittances()->where('status', RemittanceStatus::Submitted)->count(),
            ],
            'tracking' => OrderTracking::shipmentCounts($shipments),
            // Pickups the partner's riders confirmed by QR today: who, when, and how the code was read.
            'recentPickups' => ParcelCustodyTransfer::query()
                ->where('stage', ShipmentStatus::PickedUp->value)
                ->whereDate('scanned_at', today())
                ->whereHas('shipment', fn ($query) => $query->where('pickup_partner_id', $partner->id))
                ->with(['shipment:id,tracking_number,seller_order_id,status', 'shipment.sellerOrder:id,reference', 'scanner:id,name'])
                ->latest('scanned_at')
                ->limit(8)
                ->get()
                ->map(fn (ParcelCustodyTransfer $transfer) => [
                    'id' => $transfer->id,
                    'shipment_id' => $transfer->shipment_id,
                    'tracking_number' => $transfer->shipment?->tracking_number,
                    'reference' => $transfer->shipment?->sellerOrder?->reference,
                    'status' => $transfer->shipment?->status->value,
                    'status_label' => $transfer->shipment?->status->label(),
                    'rider' => $transfer->scanner?->name,
                    'rider_id' => $transfer->to_custodian_id,
                    'method' => $transfer->method,
                    'scanned_at' => $transfer->scanned_at?->toIso8601String(),
                ]),
            // Pickup monitoring: requests this partner must collect, unassigned first, with the assigned rider.
            'waiting' => $shipments()
                ->whereIn('status', [ShipmentStatus::PendingPickup, ShipmentStatus::PickupAssigned, ShipmentStatus::Assigned, ShipmentStatus::Accepted, ShipmentStatus::ArrivedAtPickup])
                ->where(fn ($query) => $query->where('flow', ShipmentStatus::FLOW_DIRECT)->orWhere('pickup_partner_id', $partner->id))
                ->with(['sellerOrder:id,reference', 'assignments' => fn ($query) => $query->whereIn('status', ['assigned', 'accepted'])->with('rider.user:id,name')])
                ->orderByRaw('case when status = ? then 0 else 1 end', [ShipmentStatus::PendingPickup->value])
                ->oldest('id')
                ->limit(8)
                ->get()
                ->map(fn (Shipment $shipment) => [
                    'id' => $shipment->id,
                    'tracking_number' => $shipment->tracking_number,
                    'status' => $shipment->status->value,
                    'status_label' => $shipment->status->label(),
                    'rider' => $shipment->assignments->first()?->rider?->user?->name,
                    'pickup' => $shipment->pickup_address['name'] ?? null,
                    'dropoff' => collect([$shipment->dropoff_address['barangay'] ?? null, $shipment->dropoff_address['city'] ?? null])->filter()->implode(', '),
                    'cod_amount' => $shipment->cod_amount,
                    'created_at' => $shipment->created_at?->toIso8601String(),
                ]),
        ]);
    }
}
