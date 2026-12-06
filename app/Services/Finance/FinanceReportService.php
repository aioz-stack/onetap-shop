<?php

namespace App\Services\Finance;

use App\Enums\CollectionStatus;
use App\Enums\RemittanceStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\TransactionType;
use App\Enums\WithdrawalStatus;
use App\Models\PartnerRemittance;
use App\Models\RiderCollection;
use App\Models\RiderRemittance;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\Transaction;
use App\Models\Withdrawal;
use Illuminate\Support\Carbon;

/**
 * Marketplace money figures. Revenue is recognised when a seller order is completed.
 */
class FinanceReportService
{
    /**
     * @return array<string, string>
     */
    public function summary(?Carbon $from = null, ?Carbon $to = null): array
    {
        $completed = SellerOrder::query()
            ->where('status', SellerOrderStatus::Completed)
            ->when($from, fn ($query) => $query->where('completed_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('completed_at', '<=', $to));

        $refunds = Transaction::query()
            ->where('type', TransactionType::Refund)
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to));

        $platformVouchers = $this->sum(Transaction::query()
            ->where('type', TransactionType::PlatformVoucher)
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to)), 'amount');
        $commission = $this->sum((clone $completed), 'commission_amount');
        // Admin fees are deducted from sellers and recognised on completion, like commission.
        // A refunded order leaves the Completed status, so its fee drops out (the ledger books the reversal).
        $adminFees = $this->sum((clone $completed), 'admin_fee');

        return [
            'gmv' => $this->sum((clone $completed), 'total'),
            'productSales' => $this->sum((clone $completed), 'items_subtotal'),
            'commission' => $commission,
            'adminFees' => $adminFees,
            'riderFees' => $this->sum((clone $completed), 'shipping_fee'),
            'platformVouchers' => $platformVouchers,
            'netRevenue' => bcsub(bcadd($commission, $adminFees, 2), $platformVouchers, 2),
            'sellerEarnings' => $this->sum((clone $completed), 'seller_earning'),
            'logisticsFees' => $this->sum(Shipment::query()
                ->where('status', ShipmentStatus::Delivered)
                ->when($from, fn ($query) => $query->where('delivered_at', '>=', $from))
                ->when($to, fn ($query) => $query->where('delivered_at', '<=', $to)), 'delivery_fee'),
            'refunds' => $this->sum($refunds, 'amount'),
            'paidOut' => $this->sum(Withdrawal::query()
                ->where('status', WithdrawalStatus::Paid)
                ->when($from, fn ($query) => $query->where('processed_at', '>=', $from))
                ->when($to, fn ($query) => $query->where('processed_at', '<=', $to)), 'amount'),
            'pendingPayouts' => $this->sum(Withdrawal::query()->whereIn('status', [WithdrawalStatus::Pending, WithdrawalStatus::Approved]), 'amount'),
        ];
    }

    /**
     * One row per month for the last N months, oldest first.
     *
     * @return list<array<string, string>>
     */
    public function monthly(int $months = 12): array
    {
        $rows = [];

        for ($offset = $months - 1; $offset >= 0; $offset--) {
            $start = Carbon::today()->startOfMonth()->subMonthsNoOverflow($offset);
            $end = $start->copy()->endOfMonth();
            $rows[] = ['month' => $start->format('Y-m'), 'label' => $start->format('M Y')] + $this->summary($start, $end);
        }

        return $rows;
    }

    /**
     * Where the COD cash is: collected by riders → counted by partners → settled with Onetap.
     * Cash is expected to move up the chain the same day; anything older is overdue.
     *
     * @return array<string, string|int>
     */
    public function cod(): array
    {
        $collections = fn () => RiderCollection::query();
        $notSettled = fn () => $collections()->where('status', '!=', CollectionStatus::RemittedToAdmin);
        $overdue = fn () => $notSettled()->whereDate('collected_at', '<', today());

        return [
            'collected' => $this->sum($collections(), 'amount_collected'),
            'collectedToday' => $this->sum($collections()->whereDate('collected_at', today()), 'amount_collected'),
            'remittedByRiders' => $this->sum($collections()->whereNotNull('rider_remittance_id'), 'amount_collected'),
            'receivedByPartners' => $this->sum($collections()->whereIn('status', [CollectionStatus::Remitted, CollectionStatus::RemittedToAdmin]), 'amount_collected'),
            'remittedByPartners' => $this->sum($collections()->whereNotNull('partner_remittance_id'), 'amount_collected'),
            'remittedToAdmin' => $this->sum($collections()->where('status', CollectionStatus::RemittedToAdmin), 'amount_collected'),
            'outstanding' => $this->sum($notSettled(), 'amount_collected'),
            'withRiders' => $this->sum($collections()->whereNull('rider_remittance_id'), 'amount_collected'),
            'pendingRiderRemittances' => $this->sum(RiderRemittance::query()->whereIn('status', [RemittanceStatus::Submitted, RemittanceStatus::Disputed]), 'remitted_amount'),
            'pendingPartnerRemittances' => $this->sum(PartnerRemittance::query()->whereIn('status', [RemittanceStatus::Submitted, RemittanceStatus::Disputed]), 'remitted_amount'),
            'overdue' => $this->sum($overdue(), 'amount_collected'),
            'overdueCount' => $overdue()->count(),
            'overdueWithRiders' => $this->sum($overdue()->whereNull('rider_remittance_id'), 'amount_collected'),
            'overdueWithPartners' => $this->sum($overdue()->whereNotNull('rider_remittance_id'), 'amount_collected'),
            'discrepancies' => $collections()->where('status', CollectionStatus::Discrepancy)->count(),
        ];
    }

    private function sum($query, string $column): string
    {
        return number_format((float) $query->sum($column), 2, '.', '');
    }
}
