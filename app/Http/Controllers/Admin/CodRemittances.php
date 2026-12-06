<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RemittanceStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Logistics\Settlements;
use App\Models\PartnerRemittance;
use App\Services\Finance\PartnerRemittanceService;
use App\Support\RemittanceReceipt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin side of COD settlement: count and confirm what each logistics partner remitted.
 */
class CodRemittances extends Controller
{
    public function __construct(private PartnerRemittanceService $settlements) {}

    public function index(Request $request): Response
    {
        $status = RemittanceStatus::tryFrom((string) $request->query('status', 'submitted')) ?? RemittanceStatus::Submitted;

        return Inertia::render('Admin/Finance/CodRemittances', [
            'remittances' => PartnerRemittance::query()
                ->where('status', $status)
                ->with('logisticsPartner:id,name')
                ->withCount('collections')
                ->latest('id')
                ->paginate(20)
                ->withQueryString()
                ->through(fn (PartnerRemittance $remittance) => Settlements::row($remittance)),
            'status' => $status->value,
            'counts' => collect(RemittanceStatus::cases())->mapWithKeys(fn ($case) => [$case->value => PartnerRemittance::query()->where('status', $case)->count()]),
        ]);
    }

    public function confirm(Request $request, PartnerRemittance $remittance): RedirectResponse
    {
        $validated = $request->validate(['received_amount' => ['required', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:500']]);
        $result = $this->settlements->confirm($remittance, $request->user(), (string) $validated['received_amount'], $validated['notes'] ?? null);

        return back()->with($result->status === RemittanceStatus::Confirmed ? 'success' : 'error', $result->status === RemittanceStatus::Confirmed
            ? "{$result->reference} confirmed. {$result->collections()->count()} COD collection(s) settled."
            : 'Saved as disputed: the cash counted differs by ₱'.number_format(abs((float) $result->discrepancy), 2).'.');
    }

    public function receipt(PartnerRemittance $remittance): Response
    {
        return Inertia::render('Shared/RemittanceReceipt', ['receipt' => RemittanceReceipt::partner($remittance), 'backHref' => '/admin/finance/cod-remittances']);
    }
}
