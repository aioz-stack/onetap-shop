<?php

namespace App\Services\Ordering;

use App\Enums\SellerOrderStatus;
use App\Models\Order;
use App\Models\SellerOrder;
use App\Services\Administration\SettingsService;
use App\Support\Money;

/**
 * The marketplace pricing rule, in one place.
 *
 * Customer pays:   Total product price + Rider fee − voucher discount
 * Seller pays:     Admin fee = Total product price × admin fee rate (5.61% by default), rounded half-up to the centavo
 * Seller earns:    Total product price − Admin fee − shop-funded voucher discount
 *
 * - Total product price: the sum of unit price × quantity for the shop's items (after running promotions).
 * - The admin fee is never added to what the customer pays. It is deducted from the seller's proceeds,
 *   once per seller order, and booked as marketplace revenue when the order completes.
 * - Rider fee: the delivery fee quoted for the drop-off location, fixed when the order is placed.
 *   Reassigning the parcel to another rider does not change it.
 *
 * Cart, checkout, order records, COD amounts, seller earnings, refunds and reports all go through this class,
 * and the computed amounts are stored on the seller order so historical records never drift.
 */
class OrderPricingService
{
    public const DEFAULT_ADMIN_FEE_RATE = '5.61';

    public function __construct(private SettingsService $settings) {}

    /**
     * The admin fee rate (percent) charged to sellers on new orders.
     */
    public function adminFeeRate(): string
    {
        return Money::format($this->settings->get('finance', 'admin_fee_rate', self::DEFAULT_ADMIN_FEE_RATE));
    }

    public function adminFee(string $productTotal, ?string $rate = null): string
    {
        $rate ??= $this->adminFeeRate();

        if (bccomp($productTotal, '0', 2) <= 0 || bccomp($rate, '0', 2) <= 0) {
            return '0.00';
        }

        return Money::round(bcdiv(bcmul($productTotal, $rate, 6), '100', 6));
    }

    /**
     * Price one shop's parcel.
     *
     * `total` is what the customer pays (no admin fee). `admin_fee` and `seller_earning` are the seller's side.
     * `$sellerFundedDiscount` is the part of the discount the shop pays for (shop vouchers); platform vouchers pass 0.
     *
     * @return array{items_subtotal: string, rider_fee: string, discount: string, total: string, admin_fee_rate: string, admin_fee: string, seller_discount: string, seller_earning: string}
     */
    public function quote(string $productTotal, string $riderFee, string $discount = '0.00', ?string $rate = null, ?string $sellerFundedDiscount = null): array
    {
        $rate = Money::format($rate ?? $this->adminFeeRate());
        $productTotal = Money::format($productTotal);
        $riderFee = Money::format($riderFee);
        $discount = Money::format($discount);
        $sellerDiscount = Money::format($sellerFundedDiscount ?? $discount);
        $adminFee = $this->adminFee($productTotal, $rate);
        $total = bcsub(bcadd($productTotal, $riderFee, 2), $discount, 2);

        return [
            'items_subtotal' => $productTotal,
            'rider_fee' => $riderFee,
            'discount' => $discount,
            'total' => bccomp($total, '0', 2) < 0 ? '0.00' : $total,
            'admin_fee_rate' => $rate,
            'admin_fee' => $adminFee,
            'seller_discount' => $sellerDiscount,
            'seller_earning' => bcsub(bcsub($productTotal, $adminFee, 2), $sellerDiscount, 2),
        ];
    }

    /**
     * Add up several shop quotes into one order. Each amount is the sum of the per-shop amounts,
     * so the order always equals the sum of its seller orders.
     *
     * @param  iterable<array<string, string>>  $quotes
     * @return array{items_subtotal: string, rider_fee: string, discount: string, total: string, admin_fee: string}
     */
    public function combine(iterable $quotes): array
    {
        $sum = ['items_subtotal' => '0.00', 'rider_fee' => '0.00', 'discount' => '0.00', 'total' => '0.00', 'admin_fee' => '0.00'];

        foreach ($quotes as $quote) {
            foreach (array_keys($sum) as $key) {
                $sum[$key] = bcadd($sum[$key], Money::format($quote[$key]), 2);
            }
        }

        return $sum;
    }

    /**
     * What the customer pays for a seller order. The admin fee is the seller's and is never part of it.
     *
     * @return array{items_subtotal: string, rider_fee: string, discount: string, total: string}
     */
    public function customerBreakdown(SellerOrder $order): array
    {
        return [
            'items_subtotal' => Money::format($order->items_subtotal),
            'rider_fee' => Money::format($order->shipping_fee),
            'discount' => Money::format($order->discount),
            'total' => Money::format($order->total),
        ];
    }

    /**
     * What the customer pays for a whole order (all shops).
     *
     * @return array{items_subtotal: string, rider_fee: string, discount: string, total: string}
     */
    public function customerOrderBreakdown(Order $order): array
    {
        return [
            'items_subtotal' => Money::format($order->items_subtotal),
            'rider_fee' => Money::format($order->shipping_total),
            'discount' => Money::format($order->discount_total),
            'total' => Money::format($order->grand_total),
        ];
    }

    /**
     * The seller's side of a seller order: product total − admin fee − shop-funded voucher (− legacy commission) = earning.
     *
     * `state` says where the fee stands: `pending` (quoted, deducted only on completion), `deducted` (completed),
     * `waived` (cancelled: no sale, no fee) or `reversed` (refunded/returned: the sale and the fee were undone).
     *
     * @return array{items_subtotal: string, admin_fee_rate: string, admin_fee: string, seller_discount: string, commission: string, seller_earning: string, state: string}
     */
    public function sellerBreakdown(SellerOrder $order): array
    {
        $state = match ($order->status) {
            SellerOrderStatus::Completed => 'deducted',
            SellerOrderStatus::Cancelled => 'waived',
            SellerOrderStatus::Refunded, SellerOrderStatus::Returned => 'reversed',
            default => 'pending',
        };

        $commission = Money::format($order->commission_amount);
        $sellerDiscount = bcsub(bcsub(bcsub(Money::format($order->items_subtotal), Money::format($order->admin_fee), 2), $commission, 2), Money::format($order->seller_earning), 2);

        return [
            'items_subtotal' => Money::format($order->items_subtotal),
            'admin_fee_rate' => Money::format($order->admin_fee_rate),
            'admin_fee' => Money::format($order->admin_fee),
            'seller_discount' => $sellerDiscount,
            'commission' => $commission,
            'seller_earning' => Money::format($order->seller_earning),
            'state' => $state,
        ];
    }
}
