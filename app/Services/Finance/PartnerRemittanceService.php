<?php

namespace App\Services\Finance;

use App\Enums\CollectionStatus;
use App\Enums\RemittanceStatus;
use App\Enums\TransactionDirection;
use App\Enums\TransactionType;
use App\Models\LogisticsPartner;
use App\Models\PartnerRemittance;
use App\Models\RiderCollection;
use App\Models\User;
use App\Services\Administration\AuditLogger;
use App\Services\Communication\Notifier;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Logistics partners hand the COD cash they received from their riders to the marketplace.
 * Only an administrator confirms it; confirmation settles the collections (Remitted to Admin).
 *
 * This is cash settlement, never revenue: sales, admin fees and seller earnings are recognised
 * when the order completes. A confirmed settlement is what lets those earnings be released.
 */
class PartnerRemittanceService
{
    public function __construct(private LedgerService $ledger, private AuditLogger $auditLogger) {}

    /**
     * Cash the partner has confirmed from its riders and not yet handed to the admin.
     *
     * @return Builder<RiderCollection>
     */
    public function outstanding(LogisticsPartner $partner): Builder
    {
        return RiderCollection::query()
            ->where('status', CollectionStatus::Remitted)
            ->whereNull('partner_remittance_id')
            ->whereHas('remittance', fn ($remittances) => $remittances->where('logistics_partner_id', $partner->id)->where('status', RemittanceStatus::Confirmed));
    }

    public function submit(LogisticsPartner $partner, User $actor, string $amount, ?string $notes = null): PartnerRemittance
    {
        return DB::transaction(function () use ($partner, $actor, $amount, $notes) {
            // Locking the rows means two submissions at once cannot both include the same collection.
            $collections = $this->outstanding($partner)->lockForUpdate()->get();

            if ($collections->isEmpty()) {
                throw ValidationException::withMessages(['amount' => 'There is no confirmed rider cash waiting to be remitted.']);
            }

            $expected = Money::format($collections->sum(fn ($collection) => (float) $collection->amount_collected));
            $remitted = Money::format($amount);

            $remittance = PartnerRemittance::query()->create([
                'reference' => RemittanceService::reference('PR'),
                'logistics_partner_id' => $partner->id,
                'remittance_date' => today()->toDateString(),
                'expected_amount' => $expected,
                'remitted_amount' => $remitted,
                'discrepancy' => bcsub($remitted, $expected, 2),
                'status' => RemittanceStatus::Submitted,
                'submitted_by' => $actor->id,
                'notes' => $notes,
            ]);

            RiderCollection::query()->whereKey($collections->pluck('id'))->update(['partner_remittance_id' => $remittance->id]);
            $this->auditLogger->log('partner_remittance.submitted', $remittance, newValues: ['expected' => $expected, 'remitted' => $remitted, 'collections' => $collections->count()], actor: $actor);
            app(Notifier::class)->partnerRemittanceSubmitted($remittance);

            return $remittance;
        });
    }

    /**
     * The admin counted the cash. A match settles every included collection; a mismatch keeps the
     * remittance disputed (the admin can confirm again once the difference is resolved).
     */
    public function confirm(PartnerRemittance $remittance, User $admin, string $receivedAmount, ?string $notes = null): PartnerRemittance
    {
        return DB::transaction(function () use ($remittance, $admin, $receivedAmount, $notes) {
            $locked = PartnerRemittance::query()->lockForUpdate()->with('logisticsPartner')->findOrFail($remittance->id);

            if ($locked->status === RemittanceStatus::Confirmed) {
                throw ValidationException::withMessages(['received_amount' => 'This remittance was already confirmed.']);
            }

            $received = Money::format($receivedAmount);
            $discrepancy = bcsub($received, (string) $locked->expected_amount, 2);
            $matches = bccomp($discrepancy, '0', 2) === 0;

            $locked->forceFill([
                'remitted_amount' => $received,
                'discrepancy' => $discrepancy,
                'status' => $matches ? RemittanceStatus::Confirmed : RemittanceStatus::Disputed,
                'confirmed_by' => $admin->id,
                'confirmed_at' => now(),
                'notes' => trim(($locked->notes ? $locked->notes."\n" : '').($notes ?? '')) ?: null,
            ])->save();

            if ($matches) {
                $locked->collections()->update(['status' => CollectionStatus::RemittedToAdmin, 'settled_at' => now()]);
                $this->ledger->record(TransactionType::CodSettlement, TransactionDirection::Credit, $received, $locked, [
                    'logistics_partner_id' => $locked->logistics_partner_id,
                    'description' => "COD settled by {$locked->logisticsPartner->name} ({$locked->reference})",
                ]);
            }

            $this->auditLogger->log($matches ? 'partner_remittance.confirmed' : 'partner_remittance.disputed', $locked, newValues: ['received' => $received, 'discrepancy' => $discrepancy], actor: $admin);
            app(Notifier::class)->partnerRemittanceReviewed($locked);

            return $locked;
        });
    }
}
