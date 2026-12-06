<?php

namespace App\Http\Middleware;

use App\Enums\RoleName;
use App\Models\SortingFacility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sorting Facility panel requests need an active facility the user works at.
 * Administrators may open the primary facility. The facility is attached to the request,
 * so controllers never trust a facility id from input.
 */
class EnsureSortingFacility
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $facility = $user?->sortingFacilities()->where('is_active', true)->orderBy('sorting_facilities.id')->first();

        if (! $facility && $user?->hasRole(RoleName::Admin)) {
            $facility = SortingFacility::primary();
        }

        if (! $facility) {
            abort(403, 'You are not assigned to an active sorting facility.');
        }

        $request->attributes->set('facility', $facility);

        return $next($request);
    }
}
