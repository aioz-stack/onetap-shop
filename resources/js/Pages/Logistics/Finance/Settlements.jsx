import { Head, Link, useForm } from '@inertiajs/react';
import { icon } from '../../../Components/AppIcon';
import { Badge, Button, Card, DataTable, EmptyState, FormField, PageHeader, Pagination, StatCard, StatusBadge, TextInput } from '../../../Components/ui';
import LogisticsLayout from '../../../Layouts/LogisticsLayout';
import { formatDate, formatDateTime, formatMoney, formatNumber } from '../../../lib/format';

export default function Settlements({ summary, outstanding, remittances }) {
  const form = useForm({ amount: summary.outstanding, notes: '' });
  const differs = form.data.amount !== '' && Number(form.data.amount) !== Number(summary.outstanding);
  const overdue = summary.oldestOutstanding && new Date(summary.oldestOutstanding).toDateString() !== new Date().toDateString();

  return (
    <LogisticsLayout>
      <Head title="Remit COD to Onetap" />
      <PageHeader title="Remit COD to Onetap" description="Hand the cash your riders remitted to Onetap the same day. Onetap confirms after counting it." />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Ready to remit" value={formatMoney(summary.outstanding)} icon={icon('cash')} tone={overdue ? 'error' : 'orange'} hint={overdue ? `Overdue since ${formatDate(summary.oldestOutstanding)}` : `${formatNumber(summary.outstandingCount)} collection(s)`} />
        <StatCard label="Still with riders" value={formatMoney(summary.withRiders)} icon={icon('bike')} tone="warning" hint="Not yet counted by you" />
        <StatCard label="Awaiting Onetap" value={formatMoney(summary.awaitingAdmin)} icon={icon('clipboard')} tone="brand" hint="Submitted or disputed" />
        <StatCard label="Settled with Onetap" value={formatMoney(summary.settled)} icon={icon('wallet')} tone="success" />
      </div>

      <div className="mt-6 grid gap-6 xl:grid-cols-3">
        <Card title="Confirmed rider cash" description="Included automatically in your next remittance" className="xl:col-span-2" bodyClassName="">
          <DataTable
            rows={outstanding}
            empty={<EmptyState title="Nothing to remit" description="Confirm rider remittances first; their cash appears here." />}
            columns={[
              { key: 'tracking_number', label: 'Waybill', render: (row) => <span><span className="block font-mono text-xs">{row.tracking_number}</span><span className="text-xs text-gray-500">{row.reference}</span></span> },
              { key: 'rider', label: 'Rider' },
              { key: 'collected_at', label: 'Collected', render: (row) => formatDateTime(row.collected_at) },
              { key: 'amount_collected', label: 'Amount', className: 'text-right', render: (row) => formatMoney(row.amount_collected) },
            ]}
          />
        </Card>

        <Card title="Submit remittance">
          {outstanding.length ? (
            <form
              className="space-y-4"
              onSubmit={(event) => {
                event.preventDefault();
                form.post('/logistics/settlements', { preserveScroll: true });
              }}
            >
              <FormField label="Cash handed to Onetap (₱)" required error={form.errors.amount} hint={differs ? `Expected ${formatMoney(summary.outstanding)}. Onetap will review the difference.` : 'Must match the confirmed rider cash.'}>
                {(id) => <TextInput id={id} type="number" min="0" step="0.01" value={form.data.amount} onChange={(event) => form.setData('amount', event.target.value)} error={form.errors.amount || differs} />}
              </FormField>
              <FormField label="Note" error={form.errors.notes}>
                {(id) => <TextInput id={id} value={form.data.notes} onChange={(event) => form.setData('notes', event.target.value)} placeholder="e.g. deposited at BDO, ref 1234" />}
              </FormField>
              <Button type="submit" className="w-full" loading={form.processing}>Submit to Onetap</Button>
            </form>
          ) : (
            <p className="text-sm text-gray-500">No confirmed rider cash waiting.</p>
          )}
        </Card>
      </div>

      <Card className="mt-6" title="Remittance history" bodyClassName="">
        <DataTable
          rows={remittances.data}
          empty={<EmptyState title="No remittances yet" />}
          columns={[
            { key: 'reference', label: 'Reference', render: (row) => <Link href={`/logistics/settlements/${row.id}/receipt`} className="font-mono text-xs text-brand-600">{row.reference}</Link> },
            { key: 'date', label: 'Day', render: (row) => formatDate(row.date) },
            { key: 'collections_count', label: 'Parcels' },
            { key: 'remitted_amount', label: 'Amount', render: (row) => formatMoney(row.remitted_amount) },
            { key: 'discrepancy', label: 'Difference', render: (row) => (Number(row.discrepancy) !== 0 ? <Badge tone="error">{formatMoney(row.discrepancy)}</Badge> : <span className="text-gray-400">—</span>) },
            { key: 'status', label: 'Status', render: (row) => <StatusBadge status={row.status} /> },
          ]}
        />
        <Pagination paginator={remittances} />
      </Card>
    </LogisticsLayout>
  );
}
