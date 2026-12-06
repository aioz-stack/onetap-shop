import { formatMoney } from '../../lib/format';

/**
 * The marketplace pricing rule, shown the same way in every panel:
 * products + admin fee (5.61%) + rider fee − voucher = total.
 *
 * Every amount comes from the server (OrderPricingService); this component never computes money itself,
 * so what the customer sees always matches the stored order, the COD amount and the reports.
 *
 * @param {{ items_subtotal: string, admin_fee_rate?: string|null, admin_fee: string, rider_fee: string, discount?: string, total: string }} pricing
 */
export default function PriceBreakdown({
  pricing,
  itemsLabel = 'Product subtotal',
  riderFeeLabel = 'Rider fee',
  totalLabel = 'Total',
  freeDelivery = false,
  className = '',
}) {
  if (!pricing) return null;

  const rate = pricing.admin_fee_rate != null ? `${Number(pricing.admin_fee_rate).toString()}%` : null;
  const row = 'flex justify-between gap-3 text-gray-600 dark:text-gray-400';

  return (
    <dl className={`space-y-2 text-sm ${className}`} data-testid="price-breakdown">
      <div className={row}>
        <dt>{itemsLabel}</dt>
        <dd>{formatMoney(pricing.items_subtotal)}</dd>
      </div>
      <div className={row}>
        <dt>Admin fee{rate ? ` (${rate})` : ''}</dt>
        <dd>{formatMoney(pricing.admin_fee)}</dd>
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
