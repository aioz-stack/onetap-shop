<?php

namespace App\Http\Controllers\Rider;

use App\Enums\AssignmentStatus;
use App\Enums\ShipmentStatus;
use App\Http\Requests\CompleteDeliveryRequest;
use App\Models\DeliveryAssignment;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Services\Logistics\DeliveryService;
use App\Support\ProofPhoto;
use App\Support\RiderJobs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Deliveries extends RiderController
{
    public const TABS = [
        'new' => 'New',
        'pickup' => 'To pick up',
        'delivery' => 'To deliver',
        'issues' => 'Issues',
        'history' => 'History',
    ];

    public function __construct(private DeliveryService $deliveries) {}

    public function index(Request $request): Response
    {
        $rider = $this->rider($request);
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? $request->query('tab') : 'new';
        $search = trim((string) $request->query('search'));
        $counts = [];

        foreach (array_keys(self::TABS) as $key) {
            $counts[$key] = self::scoped($rider, $key)->count();
        }

        return Inertia::render('Rider/Deliveries/Index', [
            'jobs' => self::scoped($rider, $tab)
                ->when($search !== '', fn ($query) => $query->whereHas('shipment', fn ($shipments) => $shipments->where('tracking_number', 'like', "%{$search}%")))
                ->when($tab === 'history', fn ($query) => $query->latest('updated_at'), fn ($query) => $query->oldest('id'))
                ->paginate(15)
                ->withQueryString()
                ->through(fn ($job) => RiderJobs::row($job)),
            'tabs' => collect(self::TABS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'filters' => ['tab' => $tab, 'search' => $search],
            'counts' => $counts,
        ]);
    }

    public function show(Request $request, Shipment $shipment): Response
    {
        $rider = $this->rider($request);
        $job = RiderJobs::find($rider, $shipment);

        return Inertia::render('Rider/Deliveries/Show', [
            'job' => RiderJobs::detail($job, route('rider.deliveries.proof-photo', $shipment)),
            'onShift' => $rider->shifts()->whereNull('ended_at')->exists(),
        ]);
    }

    public function status(Request $request, Shipment $shipment): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(DeliveryService::UPDATE_STATUSES)],
            'note' => ['nullable', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $updated = $this->deliveries->update($shipment, $this->rider($request), $validated['status'], $validated['note'] ?? null, $this->location($request));

        if ($validated['status'] === 'declined' && $updated->status === ShipmentStatus::PickupAssigned) {
            return back()->with('success', "Your logistics admin was told you cannot make it. {$shipment->tracking_number} stays on your list until they reassign it.");
        }

        if ($validated['status'] === 'declined') {
            return to_route('rider.deliveries.index')->with('success', "{$shipment->tracking_number} declined. Your dispatcher will reassign it.");
        }

        return back()->with('success', "{$updated->tracking_number}: {$updated->status->label()}.");
    }

    public function deliver(CompleteDeliveryRequest $request, Shipment $shipment): RedirectResponse
    {
        $validated = $request->validated();
        $this->deliveries->complete($shipment, $this->rider($request), $request->file('photo'), $validated);

        return back()->with('success', "{$shipment->tracking_number} delivered. Proof and cash collection saved.");
    }

    public function proofPhoto(Request $request, Shipment $shipment): StreamedResponse
    {
        RiderJobs::find($this->rider($request), $shipment);

        return ProofPhoto::response($shipment);
    }

    /**
     * @return Builder<DeliveryAssignment>
     */
    public static function scoped(RiderProfile $rider, string $tab)
    {
        $query = RiderJobs::query($rider);
        $direct = fn (array $statuses) => fn ($shipments) => $shipments->where('flow', ShipmentStatus::FLOW_DIRECT)->whereIn('status', $statuses);
        $hub = fn (array $statuses) => fn ($shipments) => $shipments->where('flow', ShipmentStatus::FLOW_HUB)->whereIn('status', $statuses);
        $either = fn (array $directStatuses, string $type, array $hubStatuses) => fn ($jobs) => $jobs
            ->whereHas('shipment', $direct($directStatuses))
            ->orWhere(fn ($hubJobs) => $hubJobs->where('type', $type)->whereHas('shipment', $hub($hubStatuses)));

        return match ($tab) {
            // Hub jobs stay "new" until the rider scans the parcel.
            'new' => $query->where('status', AssignmentStatus::Assigned),
            // Hub pickup riders carry the parcel to the sorting facility.
            'pickup' => $query->where('status', AssignmentStatus::Accepted)->where($either([ShipmentStatus::Accepted, ShipmentStatus::ArrivedAtPickup], 'pickup', [ShipmentStatus::PickedUp])),
            'delivery' => $query->whereIn('status', RiderJobs::OPEN)->where($either([ShipmentStatus::PickedUp, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery, ShipmentStatus::Rescheduled], 'delivery', [ShipmentStatus::WithDeliveryRider, ShipmentStatus::OutForDelivery])),
            'issues' => $query->whereIn('status', RiderJobs::OPEN)->where($either([ShipmentStatus::FailedDelivery, ShipmentStatus::CustomerUnavailable], 'delivery', [ShipmentStatus::DeliveryAttempted, ShipmentStatus::CustomerUnavailable, ShipmentStatus::FailedDelivery, ShipmentStatus::Refused])),
            default => $query->whereNotIn('status', RiderJobs::OPEN),
        };
    }
}
