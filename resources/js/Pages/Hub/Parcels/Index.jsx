import { Head, Link } from '@inertiajs/react';
import { FilterBar, FilterSelect } from '../../../Components/admin/Filters';
import StatusTabs from '../../../Components/admin/StatusTabs';
import { Card, DataTable, EmptyState, PageHeader, Pagination, SearchInput, StatusBadge, TrackingBadge } from '../../../Components/ui';
import HubLayout from '../../../Layouts/HubLayout';
import { formatMoney } from '../../../lib/format';

export default function Index({ parcels, tab, tabs, filters, barangays }) {
  const counts = Object.fromEntries(tabs.map((item) => [item.key, item.count]));

  return (
    <HubLayout>
      <Head title="Parcels" />
      <PageHeader title="Parcels" description="Every parcel routed through this facility, by stage. Filter by destination to sort." />
      <Card bodyClassName="">
        <StatusTabs tabs={tabs} param="tab" active={tab} counts={counts} />
        <FilterBar>
          <SearchInput value={filters.search} placeholder="Tracking number or order" className="w-full sm:w-72" />
          <FilterSelect param="barangay" value={filters.barangay} options={barangays.map((name) => ({ value: name, label: name }))} placeholder="Any destination" className="w-full sm:w-64" />
        </FilterBar>
        <DataTable
          rows={parcels.data}
          empty={<EmptyState title="No parcels here" description="Nothing in this stage right now." />}
          columns={[
            { key: 'tracking_number', label: 'Parcel', render: (row) => <Link href={`/hub/parcels/${row.id}`} className="hover:text-brand-600"><span className="block font-mono text-xs font-medium text-gray-800 dark:text-white/90">{row.tracking_number}</span><span className="text-xs text-gray-500">{row.reference} · {row.shop}</span></Link> },
            { key: 'barangay', label: 'Destination', render: (row) => <span><span className="block">{row.barangay ?? '—'}</span><span className="text-xs text-gray-500">{row.recipient}</span></span> },
            { key: 'cod_amount', label: 'COD', className: 'whitespace-nowrap', render: (row) => formatMoney(row.cod_amount) },
            { key: 'custodian', label: 'Held by', render: (row) => row.custodian ?? <span className="text-gray-400">—</span> },
            { key: 'rider', label: 'Rider', render: (row) => (row.rider ? <span><span className="block">{row.rider.name}</span><span className="text-xs text-gray-500 capitalize">{row.rider.type} · {row.rider.status}</span></span> : <span className="text-gray-400">—</span>) },
            { key: 'status', label: 'Status', render: (row) => <span><StatusBadge status={row.status} label={row.status_label} />{row.tracking?.stage && <span className="mt-1 block"><TrackingBadge tracking={row.tracking} /></span>}</span> },
            { key: 'open', label: '', className: 'text-right', render: (row) => <Link href={`/hub/parcels/${row.id}`} className="text-sm text-brand-600">Open</Link> },
          ]}
        />
        <Pagination paginator={parcels} />
      </Card>
    </HubLayout>
  );
}
