import { formatMoney } from '../../lib/format';

/**
 * What the customer pays, shown the same way in every panel: products + rider fee − voucher = total.
 * The admin fee is charged to the seller and is never part of this breakdown (see SellerEarningBreakdown).
 *
 * Every amount comes from the server (OrderPricingService); this component never computes money itself,
 * so what the customer sees always matches the stored order, the COD amount and the reports.
 *
 * @param {{ items_subtotal: string, rider_fee: string, discount?: string, total: string }} pricing
 */
export default function PriceBreakdown({ pricing, itemsLabel = 'Product subtotal', riderFeeLabel = 'Rider fee', totalLabel = 'Total', freeDelivery = false, className = '' }) {
  if (!pricing) return null;

  const row = 'flex justify-between gap-3 text-gray-600 dark:text-gray-400';

  return (
    <dl className={`space-y-2 text-sm ${className}`} data-testid="price-breakdown">
      <div className={row}>
        <dt>{itemsLabel}</dt>
        <dd>{formatMoney(pricing.items_subtotal)}</dd>
      </div>
      <div className={row}>
        <dt>{riderFeeLabel}</dt>
        <dd>{freeDelivery ? 'Free' : formatMoney(pricing.rider_fee)}</dd>
      </div>
      {Number(pricing.discount ?? 0) > 0 && (
        <div className="flex justify-between gap-3 text-success-600">
          <dt>Voucher</dt>
          <dd>−{formatMoney(pricing.discount)}</dd>
        </div>
      )}
      <div className="flex justify-between gap-3 border-t border-gray-100 pt-3 text-base font-semibold text-gray-800 dark:border-gray-800 dark:text-white/90">
        <dt>{totalLabel}</dt>
        <dd>{formatMoney(pricing.total)}</dd>
      </div>
    </dl>
  );
}

/**
 * The seller's side of an order: product total − admin fee (5.61%) − shop-funded voucher = seller earning.
 *
 * @param {{ items_subtotal: string, admin_fee_rate: string, admin_fee: string, seller_discount: string, commission: string, seller_earning: string }} settlement
 */
const STATE_NOTES = {
  pending: 'Expected: the admin fee is deducted and the earning credited only when the order is completed.',
  deducted: 'Completed: the admin fee was deducted and the net earning credited.',
  waived: 'Cancelled: no sale is recorded and no admin fee is charged.',
  reversed: 'Refunded: the sale and its admin fee were reversed.',
};

export function SellerEarningBreakdown({ settlement, earningLabel = 'Seller earns', className = '' }) {
  if (!settlement) return null;

  const row = 'flex justify-between gap-3 text-gray-600 dark:text-gray-400';
  const rate = Number(settlement.admin_fee_rate) > 0 ? ` (${Number(settlement.admin_fee_rate).toString()}%)` : '';

  if (settlement.state === 'waived' || settlement.state === 'reversed') {
    return (
      <div className={`space-y-2 text-sm ${className}`} data-testid="seller-earning-breakdown">
        <div className={row}>
          <span>Admin fee{rate}</span>
          <span>{formatMoney(0)}</span>
        </div>
        <div className="flex justify-between gap-3 border-t border-gray-100 pt-3 font-semibold text-gray-500 dark:border-gray-800">
          <span>{earningLabel}</span>
          <span>{formatMoney(0)}</span>
        </div>
        <p className="text-xs text-gray-500">{STATE_NOTES[settlement.state]}</p>
      </div>
    );
  }

  return (
    <dl className={`space-y-2 text-sm ${className}`} data-testid="seller-earning-breakdown">
      <div className={row}>
        <dt>Product total</dt>
        <dd>{formatMoney(settlement.items_subtotal)}</dd>
      </div>
      <div className={row}>
        <dt>Admin fee{rate}</dt>
        <dd>−{formatMoney(settlement.admin_fee)}</dd>
      </div>
      {Number(settlement.seller_discount) > 0 && (
        <div className={row}>
          <dt>Shop voucher</dt>
          <dd>−{formatMoney(settlement.seller_discount)}</dd>
        </div>
      )}
      {Number(settlement.commission) > 0 && (
        <div className={row}>
          <dt>Commission (older order)</dt>
          <dd>−{formatMoney(settlement.commission)}</dd>
        </div>
      )}
      <div className="flex justify-between gap-3 border-t border-gray-100 pt-3 font-semibold text-brand-700 dark:border-gray-800 dark:text-brand-400">
        <dt>{settlement.state === 'pending' ? `${earningLabel} (expected)` : earningLabel}</dt>
        <dd>{formatMoney(settlement.seller_earning)}</dd>
      </div>
      {STATE_NOTES[settlement.state] && <div className="text-xs text-gray-500">{STATE_NOTES[settlement.state]}</div>}
    </dl>
  );
}
