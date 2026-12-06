<?php

namespace App\Http\Controllers\Hub;

use App\Enums\AssignmentType;
use App\Enums\ShipmentStatus;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Models\Shop;
use App\Models\SortingFacility;
use App\Models\User;
use App\Services\Logistics\HubDispatchService;
use App\Support\ServiceLocation;
use App\Support\Waybill;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class Parcels extends HubController
{
    /**
     * Parcel lists by stage, with destination (barangay) filtering for sorting.
     *
     * @return array<string, array{label: string, statuses: list<ShipmentStatus>}>
     */
    public static function tabs(): array
    {
        return [
            'awaiting_pickup' => ['label' => 'Ready at seller', 'statuses' => [ShipmentStatus::PendingPickup]],
            'pickup' => ['label' => 'Pickup rider assigned', 'statuses' => [ShipmentStatus::PickupAssigned]],
            // Picked up and scanned by the rider: on the way here, waiting for a facility scan to be received.
            'incoming' => ['label' => 'Incoming parcels', 'statuses' => [ShipmentStatus::PickedUp]],
            'in_facility' => ['label' => 'In facility', 'statuses' => [ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility]],
            'dispatch' => ['label' => 'Waiting for delivery rider', 'statuses' => [ShipmentStatus::DeliveryAssigned]],
            'out' => ['label' => 'Out for delivery', 'statuses' => [ShipmentStatus::WithDeliveryRider, ShipmentStatus::OutForDelivery, ShipmentStatus::DeliveryAttempted, ShipmentStatus::CustomerUnavailable]],
            'exceptions' => ['label' => 'Failed / refused', 'statuses' => [ShipmentStatus::FailedDelivery, ShipmentStatus::Refused]],
            'delivered' => ['label' => 'Delivered', 'statuses' => [ShipmentStatus::Delivered]],
            'returned' => ['label' => 'Returned to seller', 'statuses' => [ShipmentStatus::ReturnedToSeller]],
        ];
    }

    public function index(Request $request): Response
    {
        $facility = $this->facility($request);
        $tabs = self::tabs();
        $tab = array_key_exists((string) $request->query('tab'), $tabs) ? (string) $request->query('tab') : 'in_facility';
        $search = trim((string) $request->query('search'));
        $barangay = (string) $request->query('barangay');
        $base = fn () => Shipment::query()->where('sorting_facility_id', $facility->id);

        $parcels = $base()
            ->whereIn('status', $tabs[$tab]['statuses'])
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('tracking_number', 'like', "%{$search}%")
                ->orWhereHas('sellerOrder', fn ($orders) => $orders->where('reference', 'like', "%{$search}%"))))
            ->when($barangay !== '', fn ($query) => $query->where('dropoff_address->barangay', $barangay))
            ->with(['sellerOrder:id,reference,shop_id', 'sellerOrder.shop:id,name', 'logisticsPartner:id,name', 'custodian', 'assignments' => fn ($query) => $query->whereIn('status', ['assigned', 'accepted'])->with('rider.user:id,name')])
            ->orderBy('dropoff_address->barangay')
            ->oldest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Shipment $shipment) => $this->row($shipment));

        return Inertia::render('Hub/Parcels/Index', [
            'facility' => $facility->only(['id', 'name', 'code']),
            'parcels' => $parcels,
            'tab' => $tab,
            'tabs' => collect($tabs)->map(fn ($definition, $key) => ['key' => $key, 'label' => $definition['label'], 'count' => $base()->whereIn('status', $definition['statuses'])->count()])->values(),
            'filters' => ['search' => $search, 'barangay' => $barangay],
            'barangays' => ServiceLocation::BARANGAYS,
        ]);
    }

    public function show(Request $request, Shipment $shipment): Response
    {
        $this->ownParcel($request, $shipment);
        $shipment->load([
            'sellerOrder.order.customer:id,name,phone', 'sellerOrder.shop:id,name', 'logisticsPartner:id,name', 'pickupPartner:id,name', 'custodian',
            'assignments.rider.user:id,name,phone', 'assignments.rider.logisticsPartner:id,name', 'statusHistories.user:id,name', 'custodyTransfers.scanner:id,name',
            'custodyTransfers.fromCustodian', 'custodyTransfers.toCustodian', 'collection',
        ]);

        // The facility dispatches delivery riders only; pickup riders are assigned by the pickup partner's logistics admin.
        $dispatchType = in_array($shipment->status, [ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility, ShipmentStatus::DeliveryAssigned], true)
            ? AssignmentType::Delivery
            : null;
        $pickupJob = $shipment->assignments->where('type', AssignmentType::Pickup)->sortByDesc('id')->first();

        return Inertia::render('Hub/Parcels/Show', [
            'canReturn' => in_array($shipment->status, [ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility], true),
            'dispatch' => $dispatchType ? [
                'type' => $dispatchType->value,
                'url' => "/hub/parcels/{$shipment->id}/{$dispatchType->value}-rider",
                'riders' => app(HubDispatchService::class)->ridersFor($shipment, $dispatchType),
                'can_unassign' => $shipment->status === ShipmentStatus::DeliveryAssigned,
            ] : null,
            'pickup' => in_array($shipment->status, [ShipmentStatus::PendingPickup, ShipmentStatus::PickupAssigned], true) ? [
                'partner' => $shipment->pickupPartner?->name,
                'rider' => $shipment->status === ShipmentStatus::PickupAssigned ? $pickupJob?->rider?->user?->name : null,
            ] : null,
            'parcel' => $this->row($shipment) + [
                'waybill' => Waybill::data($shipment),
                'customer' => $shipment->sellerOrder?->order?->customer?->only(['name', 'phone']),
                'pickup_partner' => $shipment->pickupPartner?->name,
                'assignments' => $shipment->assignments->sortByDesc('id')->values()->map(fn ($assignment) => [
                    'id' => $assignment->id,
                    'type' => $assignment->type,
                    'status' => $assignment->status->value,
                    'rider' => $assignment->rider?->user?->name,
                    'phone' => $assignment->rider?->user?->phone,
                    'partner' => $assignment->rider?->logisticsPartner?->name,
                    'created_at' => $assignment->created_at?->toIso8601String(),
                ]),
                'custody' => $shipment->custodyTransfers->sortBy('id')->values()->map(fn (ParcelCustodyTransfer $transfer) => [
                    'id' => $transfer->id,
                    'stage' => $transfer->stage,
                    'stage_label' => ShipmentStatus::tryFrom($transfer->stage)?->label() ?? $transfer->stage,
                    'from' => self::custodianName($transfer->fromCustodian),
                    'to' => self::custodianName($transfer->toCustodian),
                    'by' => $transfer->scanner?->name,
                    'method' => $transfer->method,
                    'scanned_at' => $transfer->scanned_at?->toIso8601String(),
                ]),
                'history' => $shipment->statusHistories->sortByDesc('id')->values()->map(fn ($history) => [
                    'id' => $history->id, 'to' => $history->to_status, 'label' => ShipmentStatus::tryFrom($history->to_status)?->label(), 'note' => $history->note, 'user' => $history->user?->name, 'created_at' => $history->created_at?->toIso8601String(),
                ]),
            ],
        ]);
    }

    public function assignDelivery(Request $request, Shipment $shipment, HubDispatchService $dispatch): RedirectResponse
    {
        $this->ownParcel($request, $shipment);
        $rider = RiderProfile::query()->findOrFail($request->validate(['rider_id' => ['required', 'integer']])['rider_id']);
        $dispatch->assignDelivery($shipment, $rider, $request->user());

        return back()->with('success', "Delivery rider {$rider->user->name} ({$rider->logisticsPartner->name}) assigned to {$shipment->tracking_number}.");
    }

    public function unassign(Request $request, Shipment $shipment, HubDispatchService $dispatch): RedirectResponse
    {
        $this->ownParcel($request, $shipment);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $dispatch->unassign($shipment, $request->user(), $validated['reason']);

        return back()->with('success', "Rider removed from {$shipment->tracking_number}.");
    }

    public function returnToSeller(Request $request, Shipment $shipment, HubDispatchService $dispatch): RedirectResponse
    {
        $this->ownParcel($request, $shipment);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $dispatch->returnToSeller($shipment, $request->user(), $validated['reason']);

        return back()->with('success', "{$shipment->tracking_number} is going back to the seller.");
    }

    public function waybill(Request $request, Shipment $shipment): Response
    {
        $this->ownParcel($request, $shipment);

        return Inertia::render('Shared/Waybill', ['waybill' => Waybill::data($shipment), 'backHref' => "/hub/parcels/{$shipment->id}"]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Shipment $shipment): array
    {
        $open = $shipment->assignments->first(fn ($assignment) => in_array($assignment->status->value, ['assigned', 'accepted'], true));

        return [
            'id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'reference' => $shipment->sellerOrder?->reference,
            'shop' => $shipment->sellerOrder?->shop?->name,
            'status' => $shipment->status->value,
            'tracking' => $shipment->tracking(),
            'status_label' => $shipment->status->label(),
            'barangay' => $shipment->dropoff_address['barangay'] ?? null,
            'recipient' => $shipment->dropoff_address['recipient_name'] ?? null,
            'pickup_barangay' => $shipment->pickup_address['barangay'] ?? null,
            'cod_amount' => $shipment->cod_amount,
            'partner' => $shipment->logisticsPartner?->name,
            'custodian' => self::custodianName($shipment->custodian),
            'rider' => $open ? ['name' => $open->rider?->user?->name, 'type' => $open->type, 'status' => $open->status->value] : null,
            'updated_at' => $shipment->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A readable custodian: "Shop · Santos Bakery", "Rider · Pedro Reyes", "Facility · TUG-HUB", "Customer · Juan".
     */
    public static function custodianName($custodian): ?string
    {
        return match (true) {
            $custodian instanceof Shop => "Seller · {$custodian->name}",
            $custodian instanceof RiderProfile => 'Rider · '.($custodian->user?->name ?? "#{$custodian->id}"),
            $custodian instanceof SortingFacility => "Facility · {$custodian->name}",
            $custodian instanceof User => "Customer · {$custodian->name}",
            default => null,
        };
    }
}
