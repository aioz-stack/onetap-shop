<?php

namespace App\Http\Controllers\Logistics;

use App\Enums\CollectionStatus;
use App\Enums\RemittanceStatus;
use App\Models\PartnerRemittance;
use App\Models\RiderCollection;
use App\Models\RiderRemittance;
use App\Services\Finance\PartnerRemittanceService;
use App\Support\Money;
use App\Support\RemittanceReceipt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * COD Remittance to Admin: the partner hands the cash its riders remitted to Onetap.
 */
class Settlements extends LogisticsController
{
    public function __construct(private PartnerRemittanceService $settlements) {}

    public function index(Request $request): Response
    {
        $partner = $this->partner($request);
        $outstanding = $this->settlements->outstanding($partner)->with(['shipment:id,tracking_number,seller_order_id', 'shipment.sellerOrder:id,reference', 'rider.user:id,name'])->get();
        $riderCash = RiderCollection::query()->whereHas('rider', fn ($riders) => $riders->where('logistics_partner_id', $partner->id));

        return Inertia::render('Logistics/Finance/Settlements', [
            'summary' => [
                'outstanding' => Money::format($outstanding->sum(fn ($collection) => (float) $collection->amount_collected)),
                'outstandingCount' => $outstanding->count(),
                'withRiders' => Money::format($riderCash->clone()->where(fn ($query) => $query->whereNull('rider_remittance_id')->orWhereHas('remittance', fn ($remittances) => $remittances->where('status', '!=', RemittanceStatus::Confirmed)))->sum('amount_collected')),
                'awaitingAdmin' => Money::format(PartnerRemittance::query()->where('logistics_partner_id', $partner->id)->where('status', '!=', RemittanceStatus::Confirmed)->sum('remitted_amount')),
                'settled' => Money::format($riderCash->clone()->where('status', CollectionStatus::RemittedToAdmin)->sum('amount_collected')),
                'oldestOutstanding' => $outstanding->min('collected_at')?->toIso8601String(),
            ],
            'outstanding' => $outstanding->map(fn (RiderCollection $collection) => [
                'id' => $collection->id,
                'tracking_number' => $collection->shipment?->tracking_number,
                'reference' => $collection->shipment?->sellerOrder?->reference,
                'rider' => $collection->rider?->user?->name,
                'amount_collected' => $collection->amount_collected,
                'collected_at' => $collection->collected_at?->toIso8601String(),
            ])->values(),
            'remittances' => PartnerRemittance::query()
                ->where('logistics_partner_id', $partner->id)
                ->withCount('collections')
                ->latest('id')
                ->paginate(15)
                ->withQueryString()
                ->through(fn (PartnerRemittance $remittance) => self::row($remittance)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate(['amount' => ['required', 'numeric', 'min:0', 'max:99999999'], 'notes' => ['nullable', 'string', 'max:255']]);
        $remittance = $this->settlements->submit($this->partner($request), $request->user(), (string) $validated['amount'], $validated['notes'] ?? null);

        return back()->with('success', "Remittance {$remittance->reference} submitted. Onetap will confirm once the cash is counted.");
    }

    public function receipt(Request $request, PartnerRemittance $remittance): Response
    {
        abort_unless($remittance->logistics_partner_id === $this->partner($request)->id, 404);

        return Inertia::render('Shared/RemittanceReceipt', ['receipt' => RemittanceReceipt::partner($remittance), 'backHref' => '/logistics/settlements']);
    }

    public function riderReceipt(Request $request, RiderRemittance $remittance): Response
    {
        abort_unless($remittance->logistics_partner_id === $this->partner($request)->id, 404);

        return Inertia::render('Shared/RemittanceReceipt', ['receipt' => RemittanceReceipt::rider($remittance), 'backHref' => '/logistics/remittances']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(PartnerRemittance $remittance): array
    {
        return [
            'id' => $remittance->id,
            'reference' => $remittance->reference,
            'partner' => $remittance->logisticsPartner?->name,
            'date' => $remittance->remittance_date?->toDateString(),
            'collections_count' => $remittance->collections_count ?? $remittance->collections()->count(),
            'expected_amount' => $remittance->expected_amount,
            'remitted_amount' => $remittance->remitted_amount,
            'discrepancy' => $remittance->discrepancy,
            'status' => $remittance->status->value,
            'notes' => $remittance->notes,
            'confirmed_at' => $remittance->confirmed_at?->toIso8601String(),
            'created_at' => $remittance->created_at?->toIso8601String(),
        ];
    }
}
