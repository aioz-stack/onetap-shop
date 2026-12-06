import { Head, Link } from '@inertiajs/react';
import { DateRangeFilter, FilterBar, FilterSelect } from '../../../Components/admin/Filters';
import { Card, DataTable, EmptyState, PageHeader, Pagination, SearchInput, StatusBadge } from '../../../Components/ui';
import AdminLayout from '../../../Layouts/AdminLayout';
import { formatDate, formatMoney } from '../../../lib/format';

const money = (value) => (value == null ? <span className="text-gray-400">—</span> : formatMoney(value));

export default function OrderRecords({ orders, filters, options }) {
  return (
    <AdminLayout>
      <Head title="Order transaction records" />
      <PageHeader
        title="Order transaction records"
        description="Each seller order's money: product price and rider fee paid by the customer, the 5.61% admin fee deducted from the seller, the seller's net, and where the COD cash is."
        breadcrumbs={[{ label: 'Finance', href: '/admin/finance' }, { label: 'Order records' }]}
      />
      <Card bodyClassName="">
        <FilterBar>
          <SearchInput value={filters.search} placeholder="Order number, reference or waybill" className="w-full sm:w-72" />
          <DateRangeFilter from={filters.from} to={filters.to} />
          <FilterSelect param="shop" value={filters.shop ? String(filters.shop) : ''} options={options.shops} placeholder="Any seller" />
          <FilterSelect param="rider" value={filters.rider ? String(filters.rider) : ''} options={options.riders} placeholder="Any rider" />
          <FilterSelect param="partner" value={filters.partner ? String(filters.partner) : ''} options={options.partners} placeholder="Any partner" />
          <FilterSelect param="status" value={filters.status} options={options.statuses} placeholder="Any order status" />
          <FilterSelect param="remittance" value={filters.remittance} options={options.remittance} placeholder="Any remittance status" />
        </FilterBar>
        <DataTable
          rows={orders.data}
          empty={<EmptyState title="No orders match" />}
          columns={[
            { key: 'order_number', label: 'Order', render: (row) => <Link href={`/admin/orders/${row.id}`} className="hover:text-brand-600"><span className="block font-medium text-gray-800 dark:text-white/90">{row.order_number}</span><span className="text-xs text-gray-500">{row.reference}</span></Link> },
            { key: 'seller', label: 'Seller / customer', render: (row) => <span><span className="block">{row.seller}</span><span className="text-xs text-gray-500">{row.customer}</span></span> },
            { key: 'product_price', label: 'Product price', className: 'whitespace-nowrap text-right', render: (row) => formatMoney(row.product_price) },
            { key: 'rider_fee', label: 'Rider fee', className: 'whitespace-nowrap text-right', render: (row) => formatMoney(row.rider_fee) },
            { key: 'cod_collected', label: 'COD collected', className: 'whitespace-nowrap text-right', render: (row) => money(row.cod_collected) },
            { key: 'admin_fee', label: 'Admin fee', className: 'whitespace-nowrap text-right', render: (row) => <span title={`${row.admin_fee_rate}%`}>{formatMoney(row.admin_fee)}</span> },
            { key: 'seller_net', label: 'Seller net', className: 'whitespace-nowrap text-right', render: (row) => formatMoney(row.seller_net) },
            { key: 'logistics', label: 'Logistics', render: (row) => <span className="text-xs"><span className="block">{row.logistics_partner ?? '—'}</span><span className="block text-gray-500">Pickup: {row.pickup_rider ?? '—'}</span><span className="block text-gray-500">Delivery: {row.delivery_rider ?? '—'}</span></span> },
            { key: 'status', label: 'Order', render: (row) => <span><StatusBadge status={row.status} />{row.completed_at && <span className="block text-xs text-gray-500">{formatDate(row.completed_at)}</span>}</span> },
            { key: 'remittance_status', label: 'Remittance', render: (row) => <StatusBadge status={row.remittance_status} label={row.remittance_label} /> },
          ]}
        />
        <Pagination paginator={orders} />
      </Card>
    </AdminLayout>
  );
}
