<?php

namespace App\Http\Controllers\Hub;

use App\Enums\ShipmentStatus;
use App\Models\Shipment;
use App\Support\OrderTracking;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class Dashboard extends HubController
{
    public function index(Request $request): Response
    {
        $facility = $this->facility($request);
        $base = fn () => Shipment::query()->where('sorting_facility_id', $facility->id);
        $counts = collect(Parcels::tabs())->map(fn ($tab) => $base()->whereIn('status', $tab['statuses'])->count());

        return Inertia::render('Hub/Dashboard', [
            'tracking' => OrderTracking::shipmentCounts($base),
            'facility' => $facility->only(['id', 'name', 'code']) + ['address' => $facility->address()],
            'counts' => $counts,
            'today' => [
                'received' => $base()->whereDate('received_at_facility_at', today())->count(),
                'delivered' => $base()->where('status', ShipmentStatus::Delivered)->whereDate('delivered_at', today())->count(),
            ],
            'byBarangay' => $base()
                ->whereIn('status', [ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility])
                ->get(['id', 'dropoff_address'])
                ->groupBy(fn ($shipment) => $shipment->dropoff_address['barangay'] ?? 'Unknown')
                ->map(fn ($group, $barangay) => ['barangay' => $barangay, 'count' => $group->count()])
                ->sortByDesc('count')
                ->values(),
        ]);
    }
}
