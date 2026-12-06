<?php

namespace App\Services\Finance;

use App\Enums\CollectionStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\TransactionDirection;
use App\Enums\TransactionType;
use App\Models\Commission;
use App\Models\SellerOrder;
use App\Services\Administration\SettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Money postings when a seller order completes, and the later release of the hold.
 */
class EarningsService
{
    public function __construct(private LedgerService $ledger, private SettingsService $settings) {}

    /**
     * Record commission and credit the seller's pending balance. Safe to call twice.
     */
    public function postCompletion(SellerOrder $order): void
    {
        DB::transaction(function () use ($order) {
            // Lock the order so two simultaneous completions cannot both post; the unique commissions row is the second guard.
            $order = SellerOrder::query()->lockForUpdate()->with('shop')->findOrFail($order->id);

            // Sales and the admin fee are only finalized for successfully completed orders (never pending, shipped or cancelled).
            if ($order->status !== SellerOrderStatus::Completed || Commission::query()->where('seller_order_id', $order->id)->exists()) {
                return;
            }

            Commission::query()->create([
                'seller_order_id' => $order->id,
                'rate' => $order->commission_rate,
                'base_amount' => $order->items_subtotal,
                'amount' => $order->commission_amount,
            ]);

            if (bccomp($order->commission_amount, '0', 2) > 0) {
                $this->ledger->record(TransactionType::Commission, TransactionDirection::Credit, $order->commission_amount, $order, [
                    'description' => "Commission on {$order->reference}",
                ]);
            }

            // Onetap funds platform vouchers: book the cost against marketplace revenue.
            $order->loadMissing('voucher');

            if ($order->voucher && $order->voucher->shop_id === null && bccomp((string) $order->discount, '0', 2) > 0) {
                $this->ledger->record(TransactionType::PlatformVoucher, TransactionDirection::Debit, (string) $order->discount, $order, [
                    'description' => "Platform voucher {$order->voucher->code} on {$order->reference}",
                ]);
            }

            // The seller's statement shows the gross sale, then the admin fee deducted from it; only the net is credited.
            // The rider fee is never part of either: it belongs to logistics.
            $adminFee = (string) $order->admin_fee;
            $gross = bcadd((string) $order->seller_earning, $adminFee, 2);
            $balance = bccomp($order->seller_earning, '0', 2) > 0 ? $this->ledger->creditPending($order->shop, $order->seller_earning) : $this->ledger->balanceFor($order->shop);

            if (bccomp($gross, '0', 2) > 0) {
                $this->ledger->record(TransactionType::SaleEarning, TransactionDirection::Credit, $gross, $order, [
                    'shop' => $order->shop,
                    'description' => "Sale {$order->reference} (pending)",
                ]);
            }

            // Admin revenue: deducted from the seller, linked to the order and the shop. Booked once, on completion.
            if (bccomp($adminFee, '0', 2) > 0) {
                $this->ledger->record(TransactionType::AdminFee, TransactionDirection::Debit, $adminFee, $order, [
                    'shop' => $order->shop,
                    'balance_after' => $balance->available_balance,
                    'description' => "Admin fee ({$order->admin_fee_rate}% of ₱".number_format((float) $order->items_subtotal, 2).") on {$order->reference}",
                ]);
            }
        });
    }

    /**
     * Move earnings older than the hold period from pending to available. Returns how many orders were released.
     */
    public function releaseDue(): int
    {
        $holdDays = (int) $this->settings->get('finance', 'earnings_hold_days', 3);
        $released = 0;

        SellerOrder::query()
            ->where('status', SellerOrderStatus::Completed)
            ->whereNull('earnings_released_at')
            ->where('completed_at', '<=', now()->subDays($holdDays))
            ->whereHas('commission')
            // Cash first: a COD order's earning is released only once its cash has reached Onetap.
            ->whereDoesntHave('shipment.collection', fn ($collections) => $collections->where('status', '!=', CollectionStatus::RemittedToAdmin))
            ->with('shop')
            ->chunkById(100, function ($orders) use (&$released) {
                foreach ($orders as $order) {
                    DB::transaction(function () use ($order, &$released) {
                        $locked = SellerOrder::query()->lockForUpdate()->find($order->id);

                        if ($locked->earnings_released_at) {
                            return;
                        }

                        $balance = $this->ledger->balanceFor($order->shop);
                        $amount = bccomp($balance->pending_balance, $locked->seller_earning, 2) >= 0 ? $locked->seller_earning : $balance->pending_balance;
                        $balance->pending_balance = bcsub($balance->pending_balance, $amount, 2);
                        $balance->available_balance = bcadd($balance->available_balance, $amount, 2);
                        $balance->save();

                        $locked->forceFill(['earnings_released_at' => now()])->save();
                        $released++;
                    });
                }
            });

        return $released;
    }
}
