<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Hub\Parcels;
use App\Models\Shipment;
use App\Services\Administration\AuditLogger;
use App\Services\Logistics\CustodyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Waybill QR scanning for riders and sorting-facility staff. Two steps: preview shows what the scan
 * would do (and rejects it early), confirm records the custody transfer.
 */
class ParcelScan extends Controller
{
    public function __construct(private CustodyService $custody, private AuditLogger $auditLogger) {}

    public function page(Request $request): Response
    {
        $panel = $request->routeIs('hub.*') ? 'hub' : 'rider';

        return Inertia::render('Shared/Scan', ['panel' => $panel]);
    }

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:200'], 'method' => ['nullable', Rule::in(CustodyService::METHODS)]]);
        [$shipment, $plan] = $this->logRejection($request, $validated['code'], 'preview', function () use ($request, $validated) {
            $shipment = $this->custody->resolve($validated['code']);
            $shipment->load(['sellerOrder:id,reference,shop_id,status', 'sellerOrder.shop:id,name', 'custodian', 'sortingFacility', 'items.orderItem:id,product_name,variation_label']);

            return [$shipment, $this->custody->plan($shipment, $request->user())];
        });

        return response()->json([
            'code' => $validated['code'],
            'parcel' => [
                'id' => $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'reference' => $shipment->sellerOrder?->reference,
                'shop' => $shipment->sellerOrder?->shop?->name,
                'status_label' => $shipment->status->label(),
                'recipient' => $shipment->dropoff_address['recipient_name'] ?? null,
                'barangay' => $shipment->dropoff_address['barangay'] ?? null,
                'cod_amount' => $shipment->cod_amount,
                // What the rider checks before confirming a pickup: seller, where, and what is in the parcel.
                'seller' => ['name' => $shipment->pickup_address['name'] ?? $shipment->sellerOrder?->shop?->name, 'phone' => $shipment->pickup_address['phone'] ?? null],
                'pickup_address' => collect([$shipment->pickup_address['street'] ?? null, $shipment->pickup_address['barangay'] ?? null, $shipment->pickup_address['city'] ?? null, $shipment->pickup_address['province'] ?? null])->filter()->implode(', '),
                'items' => $shipment->items->map(fn ($item) => ['name' => $item->orderItem?->product_name, 'variation' => $item->orderItem?->variation_label, 'quantity' => $item->quantity])->values(),
            ],
            'method' => $validated['method'] ?? 'scan',
            'action' => [
                'stage' => $plan['stage']->value,
                'label' => $plan['stage']->label(),
                'from' => Parcels::custodianName($shipment->custodian),
                'to' => Parcels::custodianName($plan['to']),
            ],
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:200'],
            'method' => ['nullable', Rule::in(CustodyService::METHODS)],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $shipment = $this->logRejection($request, $validated['code'], 'confirm', fn () => $this->custody->scan($validated['code'], $request->user(), $validated['method'] ?? 'scan', [
            'lat' => $validated['lat'] ?? null,
            'lng' => $validated['lng'] ?? null,
        ]));

        $how = ['scan' => 'camera scan', 'upload' => 'uploaded QR image', 'manual' => 'typed code'][$validated['method'] ?? 'scan'];

        return back()->with('success', "{$shipment->tracking_number}: {$shipment->status->label()} at ".now()->format('M j, Y g:i:s A')." ({$how}). Custody recorded.");
    }

    /**
     * Every refused scan (wrong rider, no assignment, duplicate, unknown code) goes to the activity log
     * with the reason; the waybill's secret token is never logged.
     *
     * @template T
     *
     * @param  callable(): T  $attempt
     * @return T
     */
    private function logRejection(Request $request, string $code, string $step, callable $attempt): mixed
    {
        try {
            return $attempt();
        } catch (ValidationException $exception) {
            $tracking = str_starts_with(trim($code), Shipment::QR_PREFIX) ? strtok(substr(trim($code), strlen(Shipment::QR_PREFIX)), ':') : null;
            $shipment = $tracking ? Shipment::query()->where('tracking_number', $tracking)->first() : null;

            $this->auditLogger->log('parcel.scan_rejected', $shipment, null, [
                'tracking_number' => $tracking ?: null,
                'step' => $step,
                'method' => $request->input('method', 'scan'),
                'reason' => collect($exception->errors())->flatten()->first(),
                'rider_profile_id' => $request->user()->riderProfile?->id,
            ], $request->user());

            throw $exception;
        }
    }
}
