import { Link } from '@inertiajs/react';
import { icon } from '../AppIcon';
import { StatusBadge } from './Badge';
import StatCard from './StatCard';
import { formatNumber } from '../../lib/format';

/**
 * Order tracking stage shared by every panel: To Ship → Sorting Facility → Out for Delivery →
 * Successfully Delivered. The server derives it from the parcel's QR scans (App\Support\OrderTracking).
 */
export const TRACKING_STAGES = [
  { key: 'to_ship', label: 'To Ship', icon: 'box', tone: 'warning' },
  { key: 'sorting_facility', label: 'Sorting Facility', icon: 'store', tone: 'orange' },
  { key: 'out_for_delivery', label: 'Out for Delivery', icon: 'truck', tone: 'brand' },
  { key: 'delivered', label: 'Successfully Delivered', icon: 'clipboard', tone: 'success' },
];

/** The stage as a badge; falls back to the plain status for cancelled / returned orders. */
export function TrackingBadge({ tracking, status }) {
  if (!tracking?.stage) {
    return status ? <StatusBadge status={status} /> : null;
  }

  return <StatusBadge status={tracking.stage} label={tracking.label} />;
}

/** Step bar with the current stage highlighted and the scan detail underneath. */
export function TrackingProgress({ tracking }) {
  if (!tracking?.steps?.length || tracking.index < 0) {
    return null;
  }

  return (
    <div>
      <ol className="grid gap-1" style={{ gridTemplateColumns: `repeat(${tracking.steps.length}, minmax(0, 1fr))` }} aria-label="Order tracking">
        {tracking.steps.map((step, index) => {
          const done = index <= tracking.index;
          const current = index === tracking.index;

          return (
            <li key={step.key} className="text-center" aria-current={current ? 'step' : undefined}>
              <span className={`mx-auto block h-1.5 rounded-full ${done ? 'bg-brand-500' : 'bg-gray-200 dark:bg-gray-800'}`} />
              <span className={`mt-2 block text-[11px] sm:text-xs ${current ? 'font-semibold text-brand-700 dark:text-brand-400' : done ? 'font-medium text-brand-700/80 dark:text-brand-400/80' : 'text-gray-400'}`}>{step.label}</span>
            </li>
          );
        })}
      </ol>
      {tracking.detail && <p className="mt-3 text-sm text-gray-600 dark:text-gray-400">{tracking.detail}</p>}
    </div>
  );
}

/**
 * One card per stage with its count. `hrefFor(stageKey)` makes the cards links; `labels` overrides wording.
 */
export function TrackingStageCards({ counts, hrefFor, labels = {}, hints = {} }) {
  if (!counts) {
    return null;
  }

  return (
    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      {TRACKING_STAGES.map((stage) => {
        const card = <StatCard label={labels[stage.key] ?? stage.label} value={formatNumber(counts[stage.key] ?? 0)} icon={icon(stage.icon)} tone={stage.tone} hint={hints[stage.key]} />;
        const href = hrefFor?.(stage.key);

        return href ? (
          <Link key={stage.key} href={href}>
            {card}
          </Link>
        ) : (
          <div key={stage.key}>{card}</div>
        );
      })}
    </div>
  );
}
