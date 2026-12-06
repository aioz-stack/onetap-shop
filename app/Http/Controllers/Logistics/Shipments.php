<?php

namespace App\Http\Controllers\Logistics;

use App\Enums\ShipmentStatus;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Services\Logistics\DispatchService;
use App\Services\Logistics\HubDispatchService;
use App\Services\Logistics\ShipmentStatusService;
use App\Support\ProofPhoto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Shipments extends LogisticsController
{
    public function __construct(private DispatchService $dispatch, private ShipmentStatusService $statuses, private HubDispatchService $hub) {}

    public function index(Request $request): Response
    {
        $partner = $this->partner($request);
        $tabs = ShipmentStatus::tabs();
        $tab = array_key_exists((string) $request->query('tab'), $tabs) ? $request->query('tab') : 'incoming';
        $search = trim((string) $request->query('search'));
        $riderId = $request->integer('rider') ?: null;
        $mine = fn () => Shipment::query()->forPartner($partner->id);
        $counts = [];

        foreach ($tabs as $key => $definition) {
            $counts[$key] = $mine()->inTab($definition)->count();
        }

        return Inertia::render('Logistics/Shipments/Index', [
            'shipments' => $mine()
                ->with(['sellerOrder:id,reference', 'assignments' => fn ($query) => $query->latest('id'), 'assignments.rider.user:id,name'])
                ->inTab($tabs[$tab])
                ->when($riderId, fn ($query) => $query->whereHas('assignments', fn ($assignments) => $assignments->where('rider_profile_id', $riderId)->whereIn('status', ['assigned', 'accepted'])))
                ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                    ->where('tracking_number', 'like', "%{$search}%")
                    ->orWhereHas('sellerOrder', fn ($orders) => $orders->where('reference', 'like', "%{$search}%"))))
                ->oldest('updated_at')
                ->paginate(20)
                ->withQueryString()
                ->through(fn (Shipment $shipment) => $this->row($shipment)),
            'tabs' => collect($tabs)->map(fn ($definition, $key) => ['key' => $key, 'label' => $definition['label']])->values(),
            'filters' => ['tab' => $tab, 'search' => $search, 'rider' => $riderId],
            'counts' => $counts,
            'riders' => $this->riderOptions($request),
        ]);
    }

    public function show(Request $request, Shipment $shipment): Response
    {
        $this->authorizeShipment($request, $shipment, view: true);
        $shipment->load(['sellerOrder', 'sellerOrder.shop:id,name', 'items.orderItem:id,product_name,variation_label', 'statusHistories.user:id,name', 'assignments.rider.user:id,name,phone', 'proof', 'collection', 'custodyTransfers.toCustodian']);

        return Inertia::render('Logistics/Shipments/Show', [
            'shipment' => $this->row($shipment) + [
                'pickup_address' => $shipment->pickup_address,
                'dropoff_address' => $shipment->dropoff_address,
                'shop' => $shipment->sellerOrder?->shop?->name,
                'pricing' => $shipment->sellerOrder?->pricing(),
                'items' => $shipment->items->map(fn ($item) => ['name' => $item->orderItem?->product_name, 'variation' => $item->orderItem?->variation_label, 'quantity' => $item->quantity]),
                'history' => $shipment->statusHistories->sortByDesc('id')->values()->map(fn ($history) => [
                    'id' => $history->id,
                    'to' => $history->to_status,
                    'note' => $history->note,
                    'user' => $history->user?->name,
                    'has_location' => $history->lat !== null,
                    'created_at' => $history->created_at?->toIso8601String(),
                ]),
                'assignments' => $shipment->assignments->sortByDesc('id')->values()->map(fn ($assignment) => [
                    'id' => $assignment->id,
                    'rider' => $assignment->rider?->user?->name,
                    'phone' => $assignment->rider?->user?->phone,
                    'type' => $assignment->type->value,
                    'status' => $assignment->status->value,
                    'created_at' => $assignment->created_at?->toIso8601String(),
                ]),
                'proof' => $shipment->proof ? [
                    'recipient_name' => $shipment->proof->recipient_name,
                    'recipient_relation' => $shipment->proof->recipient_relation,
                    'delivered_at' => $shipment->proof->delivered_at?->toIso8601String(),
                    'has_location' => $shipment->proof->lat !== null,
                    'lat' => $shipment->proof->lat,
                    'lng' => $shipment->proof->lng,
                    'photo_url' => route('logistics.shipments.proof-photo', $shipment),
                ] : null,
                'collection' => $shipment->collection ? $shipment->collection->only(['amount_due', 'amount_collected']) + ['status' => $shipment->collection->status->value] : null,
                // Recorded by the pickup rider's QR scan: which rider, and the date and time.
                'pickup_confirmation' => ($pickup = $shipment->custodyTransfers->firstWhere('stage', ShipmentStatus::PickedUp->value)) ? [
                    'rider' => $pickup->toCustodian?->user?->name,
                    'rider_id' => $pickup->to_custodian_id,
                    'at' => $pickup->scanned_at?->toIso8601String(),
                    'method' => $pickup->method,
                ] : null,
                // Hub-flow parcels are dispatched by the sorting facility; partners only follow them here.
                // Hub parcels: only the pickup partner's admin, only for the pickup; the facility dispatches the rest.
                'can' => $shipment->isHubFlow() ? [
                    'assign' => self::canDispatchHubPickup($shipment, $request->user()),
                    'unassign' => self::canDispatchHubPickup($shipment, $request->user()) && $shipment->status === ShipmentStatus::PickupAssigned,
                    'reschedule' => false,
                    'return' => false,
                ] : [
                    'assign' => in_array($shipment->status, [ShipmentStatus::PendingPickup, ShipmentStatus::Assigned, ShipmentStatus::Accepted, ShipmentStatus::Rescheduled], true),
                    'unassign' => in_array($shipment->status, [ShipmentStatus::Assigned, ShipmentStatus::Accepted, ShipmentStatus::ArrivedAtPickup], true),
                    'reschedule' => in_array($shipment->status, [ShipmentStatus::FailedDelivery, ShipmentStatus::CustomerUnavailable], true),
                    'return' => $shipment->canMoveTo(ShipmentStatus::ReturnedToSeller),
                ],
            ],
            'riders' => $this->riderOptions($request),
        ]);
    }

    public function assign(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->authorizeShipment($request, $shipment);
        $validated = $request->validate(['rider_id' => ['required', 'integer']]);
        $rider = RiderProfile::query()->with('user')->find($validated['rider_id']);

        if (! $rider) {
            return back()->withErrors(['rider_id' => 'Choose one of your riders.']);
        }

        // Hub-flow pickup requests: this partner's logistics admin assigns (or reassigns) the pickup rider.
        $shipment->isHubFlow()
            ? $this->hub->assignPickup($shipment, $rider, $request->user())
            : $this->dispatch->assign($shipment, $rider, $request->user());

        return back()->with('success', "{$shipment->tracking_number} assigned to {$rider->user->name}.");
    }

    public function unassign(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->authorizeShipment($request, $shipment);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $shipment->isHubFlow()
            ? $this->hub->unassign($shipment, $request->user(), $validated['reason'])
            : $this->dispatch->unassign($shipment, $request->user(), $validated['reason']);

        return back()->with('success', 'Rider removed. The shipment is back in the pickup queue.');
    }

    public function reschedule(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->authorizeShipment($request, $shipment);
        $validated = $request->validate(['note' => ['required', 'string', 'max:255'], 'scheduled_at' => ['nullable', 'date', 'after:now']]);
        $this->statuses->transition($shipment, ShipmentStatus::Rescheduled, $request->user(), $validated['note']);

        if (filled($validated['scheduled_at'] ?? null)) {
            $shipment->refresh()->forceFill(['scheduled_at' => $validated['scheduled_at']])->save();
        }

        return back()->with('success', 'Redelivery scheduled. Assign a rider to take it out again.');
    }

    public function returnToSeller(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->authorizeShipment($request, $shipment);
        $validated = $request->validate(['note' => ['required', 'string', 'max:255']]);
        $this->statuses->transition($shipment, ShipmentStatus::ReturnedToSeller, $request->user(), "Returned to seller: {$validated['note']}");

        return back()->with('success', 'Marked as returned to the seller. The items go back to their stock.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Shipment $shipment): array
    {
        $current = $shipment->assignments->first(fn ($assignment) => in_array($assignment->status->value, ['assigned', 'accepted'], true));

        return [
            'id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'status' => $shipment->status->value,
            'status_label' => $shipment->status->label(),
            'tracking' => $shipment->tracking(),
            'can_assign' => $shipment->isHubFlow()
                ? in_array($shipment->status, [ShipmentStatus::PendingPickup, ShipmentStatus::PickupAssigned], true) && $shipment->pickup_partner_id === $this->partner(request())->id
                : in_array($shipment->status, [ShipmentStatus::PendingPickup, ShipmentStatus::Assigned, ShipmentStatus::Accepted, ShipmentStatus::Rescheduled], true),
            'flow' => $shipment->flow,
            'order' => $shipment->sellerOrder?->reference,
            'pickup' => collect([$shipment->pickup_address['name'] ?? null, $shipment->pickup_address['barangay'] ?? null])->filter()->implode(' · '),
            'dropoff' => collect([$shipment->dropoff_address['recipient_name'] ?? null, $shipment->dropoff_address['barangay'] ?? null, $shipment->dropoff_address['city'] ?? null])->filter()->implode(' · '),
            'cod_amount' => $shipment->cod_amount,
            'delivery_fee' => $shipment->delivery_fee,
            'attempts' => $shipment->attempts,
            'rider' => $current?->rider?->user?->name,
            'rider_id' => $current?->rider_profile_id,
            'scheduled_at' => $shipment->scheduled_at?->toIso8601String(),
            'updated_at' => $shipment->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function riderOptions(Request $request): array
    {
        return $this->dispatch->availableRiders($this->partner($request))
            ->map(fn (RiderProfile $rider) => ['value' => $rider->id, 'label' => "{$rider->user->name} · {$rider->availability->label()} · {$rider->open_jobs} open"])
            ->all();
    }

    public function proofPhoto(Request $request, Shipment $shipment): StreamedResponse
    {
        $this->authorizeShipment($request, $shipment, view: true);

        return ProofPhoto::response($shipment);
    }

    /**
     * Direct flow: partners act on parcels they deliver. Hub flow: the pickup partner's logistics admin
     * assigns and changes the pickup rider until the parcel is picked up; everything after that is the
     * sorting facility's. Either partner may view the parcel. Enforced here, not just by hidden buttons.
     */
    private function authorizeShipment(Request $request, Shipment $shipment, bool $view = false): void
    {
        $partnerId = $this->partner($request)->id;

        abort_unless($shipment->logistics_partner_id === $partnerId || $shipment->pickup_partner_id === $partnerId, 404);

        if ($view) {
            return;
        }

        if ($shipment->isHubFlow()) {
            $pickupAction = $request->routeIs('logistics.shipments.assign', 'logistics.shipments.unassign');
            abort_unless($pickupAction && self::canDispatchHubPickup($shipment, $request->user()), 403, 'Only the pickup is yours to dispatch. The sorting facility handles this parcel now.');

            return;
        }

        abort_unless($shipment->logistics_partner_id === $partnerId, 404);
    }

    /**
     * Whether this logistics admin may assign or change the pickup rider of a hub-flow parcel right now.
     */
    public static function canDispatchHubPickup(Shipment $shipment, $user): bool
    {
        return in_array($shipment->status, [ShipmentStatus::PendingPickup, ShipmentStatus::PickupAssigned], true)
            && HubDispatchService::isPickupAdmin($shipment, $user);
    }
}
