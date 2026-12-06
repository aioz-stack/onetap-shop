<?php

namespace App\Http\Controllers\Hub;

use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Models\SortingFacility;
use Illuminate\Http\Request;

/**
 * Base for Sorting Facility panel controllers: the facility comes from EnsureSortingFacility.
 */
abstract class HubController extends Controller
{
    protected function facility(Request $request): SortingFacility
    {
        return $request->attributes->get('facility');
    }

    /**
     * Parcels routed through this facility. Anything else is a 404, never a 403, so ids cannot be probed.
     */
    protected function ownParcel(Request $request, Shipment $shipment): Shipment
    {
        abort_unless($shipment->sorting_facility_id === $this->facility($request)->id, 404);

        return $shipment;
    }
}
