<?php

namespace App\Services\Ordering;

use App\Models\Order;
use App\Models\SellerOrder;
use App\Services\Administration\SettingsService;
use App\Support\Money;

/**
 * The marketplace pricing rule, in one place:
 *
 *     Final customer price = Total product price + (Total product price × admin fee rate) + Rider fee − voucher discount
 *
 * - Total product price: the sum of unit price × quantity for the shop's items (after running promotions).
 * - Admin fee: the admin fee rate (5.61% by default) of the total product price, rounded half-up to the centavo.
 *   It is charged once per seller order, to the customer, and never deducted from the seller or rider.
 * - Rider fee: the delivery fee quoted for the drop-off location, fixed when the order is placed.
 *   Reassigning the parcel to another rider does not change what the customer pays.
 *
 * Cart, checkout, order records, COD amounts, refunds and reports all go through this class,
 * and the computed amounts are stored on the seller order so historical records never drift.
 */
class OrderPricingService
{
    public const DEFAULT_ADMIN_FEE_RATE = '5.61';

    public function __construct(private SettingsService $settings) {}

    /**
     * The admin fee rate (percent) applied to new orders.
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
     * @return array{items_subtotal: string, admin_fee_rate: string, admin_fee: string, rider_fee: string, discount: string, total: string}
     */
    public function quote(string $productTotal, string $riderFee, string $discount = '0.00', ?string $rate = null): array
    {
        $rate = Money::format($rate ?? $this->adminFeeRate());
        $productTotal = Money::format($productTotal);
        $riderFee = Money::format($riderFee);
        $discount = Money::format($discount);
        $adminFee = $this->adminFee($productTotal, $rate);
        $total = bcsub(bcadd(bcadd($productTotal, $adminFee, 2), $riderFee, 2), $discount, 2);

        return [
            'items_subtotal' => $productTotal,
            'admin_fee_rate' => $rate,
            'admin_fee' => $adminFee,
            'rider_fee' => $riderFee,
            'discount' => $discount,
            'total' => bccomp($total, '0', 2) < 0 ? '0.00' : $total,
        ];
    }

    /**
     * Add up several shop quotes into one order total. The order's admin fee is the sum of the
     * per-shop fees, so the order total always equals the sum of its seller order totals.
     *
     * @param  iterable<array{items_subtotal: string, admin_fee: string, rider_fee: string, discount: string, total: string}>  $quotes
     * @return array{items_subtotal: string, admin_fee: string, rider_fee: string, discount: string, total: string}
     */
    public function combine(iterable $quotes): array
    {
        $sum = ['items_subtotal' => '0.00', 'admin_fee' => '0.00', 'rider_fee' => '0.00', 'discount' => '0.00', 'total' => '0.00'];

        foreach ($quotes as $quote) {
            foreach (array_keys($sum) as $key) {
                $sum[$key] = bcadd($sum[$key], Money::format($quote[$key]), 2);
            }
        }

        return $sum;
    }

    /**
     * The stored breakdown of a seller order, as every panel and the API show it.
     *
     * @return array{items_subtotal: string, admin_fee_rate: string, admin_fee: string, rider_fee: string, discount: string, total: string}
     */
    public function breakdown(SellerOrder $order): array
    {
        return [
            'items_subtotal' => Money::format($order->items_subtotal),
            'admin_fee_rate' => Money::format($order->admin_fee_rate),
            'admin_fee' => Money::format($order->admin_fee),
            'rider_fee' => Money::format($order->shipping_fee),
            'discount' => Money::format($order->discount),
            'total' => Money::format($order->total),
        ];
    }

    /**
     * The stored breakdown of a whole customer order (all shops).
     *
     * @return array{items_subtotal: string, admin_fee_rate: string|null, admin_fee: string, rider_fee: string, discount: string, total: string}
     */
    public function orderBreakdown(Order $order): array
    {
        return [
            'items_subtotal' => Money::format($order->items_subtotal),
            'admin_fee_rate' => $order->relationLoaded('sellerOrders') ? Money::format($order->sellerOrders->first()?->admin_fee_rate) : null,
            'admin_fee' => Money::format($order->admin_fee_total),
            'rider_fee' => Money::format($order->shipping_total),
            'discount' => Money::format($order->discount_total),
            'total' => Money::format($order->grand_total),
        ];
    }

    /**
     * The admin fee portion returned with a refund of $itemsAmount worth of products.
     * A full refund returns exactly the admin fee charged, so no centavo is left over from rounding.
     */
    public function refundableAdminFee(SellerOrder $order, string $itemsAmount): string
    {
        $itemsAmount = Money::format($itemsAmount);

        if (bccomp($itemsAmount, Money::format($order->items_subtotal), 2) >= 0) {
            return Money::format($order->admin_fee);
        }

        $fee = $this->adminFee($itemsAmount, Money::format($order->admin_fee_rate));

        return bccomp($fee, Money::format($order->admin_fee), 2) > 0 ? Money::format($order->admin_fee) : $fee;
    }
}
