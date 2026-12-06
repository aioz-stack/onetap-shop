import { Head, Link } from '@inertiajs/react';
import { icon } from '../../Components/AppIcon';
import { Button, Card, EmptyState, PageHeader, StatCard, TrackingStageCards } from '../../Components/ui';
import HubLayout from '../../Layouts/HubLayout';
import { formatNumber } from '../../lib/format';

export default function Dashboard({ facility, counts, today, byBarangay, tracking }) {
  const cards = [
    { key: 'awaiting_pickup', label: 'Ready at seller', icon: 'store', tone: 'warning', hint: 'Need a pickup rider' },
    { key: 'pickup', label: 'Pickup rider assigned', icon: 'bike', tone: 'gray', hint: 'Rider on the way to the seller' },
    { key: 'incoming', label: 'Incoming parcels', icon: 'truck', tone: 'orange', hint: 'Picked up. Scan them in on arrival' },
    { key: 'in_facility', label: 'In facility', icon: 'box', tone: 'brand', hint: `${formatNumber(today.received)} received today` },
    { key: 'dispatch', label: 'Waiting for delivery rider', icon: 'clipboard', tone: 'warning', hint: 'Assigned, not yet scanned out' },
    { key: 'out', label: 'Out for delivery', icon: 'truck', tone: 'brand' },
    { key: 'exceptions', label: 'Failed / refused', icon: 'receipt', tone: counts.exceptions ? 'error' : 'gray', hint: 'Must come back to the facility' },
    { key: 'delivered', label: 'Delivered', icon: 'star', tone: 'success', hint: `${formatNumber(today.delivered)} today` },
    { key: 'returned', label: 'Returned to seller', icon: 'receipt', tone: 'gray' },
  ];

  return (
    <HubLayout>
      <Head title="Sorting facility" />
      <PageHeader title={facility.name} description={`${facility.code} · ${facility.address}`} actions={<Button size="sm" href="/hub/parcels?tab=in_facility">Sort parcels</Button>} />

      <section className="mb-6">
        <h2 className="mb-3 text-sm font-semibold text-gray-700 dark:text-gray-300">Order tracking</h2>
        <TrackingStageCards counts={tracking} hrefFor={(stage) => `/hub/parcels?tab=${{ to_ship: 'awaiting_pickup', sorting_facility: 'in_facility', out_for_delivery: 'out', delivered: 'delivered' }[stage]}`} />
      </section>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {cards.map((card) => (
          <Link key={card.key} href={`/hub/parcels?tab=${card.key}`}>
            <StatCard label={card.label} value={formatNumber(counts[card.key] ?? 0)} icon={icon(card.icon)} tone={card.tone} hint={card.hint} />
          </Link>
        ))}
      </div>

      <Card className="mt-6" title="In the facility by destination" description="Parcels waiting to be sorted and dispatched, by barangay">
        {byBarangay.length ? (
          <ul className="divide-y divide-gray-100 text-sm dark:divide-gray-800">
            {byBarangay.map((row) => (
              <li key={row.barangay} className="flex items-center justify-between py-2.5 first:pt-0">
                <Link href={`/hub/parcels?tab=in_facility&barangay=${encodeURIComponent(row.barangay)}`} className="hover:text-brand-600">{row.barangay}</Link>
                <span className="font-medium text-gray-800 dark:text-white/90">{formatNumber(row.count)}</span>
              </li>
            ))}
          </ul>
        ) : (
          <EmptyState title="The facility is empty" description="Parcels appear here once a pickup rider hands them over and you scan them in." />
        )}
      </Card>
    </HubLayout>
  );
}
