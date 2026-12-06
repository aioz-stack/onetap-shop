import { Head, Link } from '@inertiajs/react';
import ActionButton from '../../../Components/admin/ActionButton';
import StatusTabs from '../../../Components/admin/StatusTabs';
import { Badge, Card, DataTable, EmptyState, PageHeader, Pagination, StatusBadge } from '../../../Components/ui';
import AdminLayout from '../../../Layouts/AdminLayout';
import { formatDate, formatMoney } from '../../../lib/format';

export default function CodRemittances({ remittances, status, counts }) {
  return (
    <AdminLayout>
      <Head title="COD remittances" />
      <PageHeader title="COD remittances" description="Logistics partners hand over their riders' COD cash. Count it and confirm; only confirmed cash is settled. This is cash settlement, not revenue." />
      <Card bodyClassName="">
        <StatusTabs tabs={[{ key: 'submitted', label: 'To confirm' }, { key: 'disputed', label: 'Disputed' }, { key: 'confirmed', label: 'Confirmed' }]} active={status} counts={counts} />
        <DataTable
          rows={remittances.data}
          empty={<EmptyState title={status === 'submitted' ? 'Nothing to confirm' : `No ${status} remittances`} />}
          columns={[
            { key: 'reference', label: 'Reference', render: (row) => <Link href={`/admin/finance/cod-remittances/${row.id}/receipt`} className="font-mono text-xs text-brand-600">{row.reference}</Link> },
            { key: 'partner', label: 'Logistics partner' },
            { key: 'date', label: 'Day', render: (row) => formatDate(row.date) },
            { key: 'collections_count', label: 'Parcels' },
            { key: 'expected_amount', label: 'Expected', render: (row) => formatMoney(row.expected_amount) },
            { key: 'remitted_amount', label: status === 'submitted' ? 'Declared' : 'Counted', render: (row) => formatMoney(row.remitted_amount) },
            { key: 'discrepancy', label: 'Difference', render: (row) => (Number(row.discrepancy) !== 0 ? <Badge tone="error">{formatMoney(row.discrepancy)}</Badge> : <span className="text-gray-400">—</span>) },
            { key: 'status', label: 'Status', render: (row) => <StatusBadge status={row.status} /> },
            {
              key: 'actions',
              label: '',
              className: 'text-right',
              render: (row) =>
                row.status !== 'confirmed' && (
                  <ActionButton
                    url={`/admin/finance/cod-remittances/${row.id}/confirm`}
                    label={row.status === 'disputed' ? 'Recount' : 'Count & confirm'}
                    variant="primary"
                    message={`Expected ${formatMoney(row.expected_amount)} from ${row.partner}. Enter the cash actually received.`}
                    fields={[
                      { name: 'received_amount', label: 'Cash received (₱)', type: 'text', required: true, placeholder: row.expected_amount },
                      { name: 'notes', label: 'Notes', type: 'text' },
                    ]}
                  />
                ),
            },
          ]}
        />
        <Pagination paginator={remittances} />
      </Card>
    </AdminLayout>
  );
}
