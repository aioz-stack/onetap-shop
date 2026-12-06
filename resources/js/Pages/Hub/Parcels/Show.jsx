import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import HubDispatch from '../../../Components/logistics/HubDispatch';
import WaybillQr from '../../../Components/store/WaybillQr';
import { Button, Card, PageHeader, StatusBadge, TextInput } from '../../../Components/ui';
import HubLayout from '../../../Layouts/HubLayout';
import { formatDateTime, formatMoney } from '../../../lib/format';

function Line({ label, children }) {
  return (
    <div className="flex justify-between gap-4 py-1.5 text-sm">
      <dt className="text-gray-500">{label}</dt>
      <dd className="text-right text-gray-800 dark:text-white/90">{children ?? '—'}</dd>
    </div>
  );
}

function ReturnToSeller({ parcelId }) {
  const [reason, setReason] = useState('');

  return (
    <Card title="Return to seller" description="For parcels that cannot be delivered. The seller order is marked returned and its stock restored.">
      <form
        className="space-y-2"
        onSubmit={(event) => {
          event.preventDefault();
          router.post(`/hub/parcels/${parcelId}/return-to-seller`, { reason }, { preserveScroll: true });
        }}
      >
        <TextInput aria-label="Reason" value={reason} onChange={(event) => setReason(event.target.value)} placeholder="e.g. refused twice by the customer" />
        <Button type="submit" variant="danger" disabled={!reason.trim()} className="w-full">Return to seller</Button>
      </form>
    </Card>
  );
}

export default function Show({ parcel, dispatch, pickup, canReturn }) {
  const { waybill } = parcel;

  return (
    <HubLayout>
      <Head title={parcel.tracking_number} />
      <PageHeader
        title={parcel.tracking_number}
        description={`${parcel.reference} · ${parcel.shop}`}
        actions={<Button size="sm" variant="secondary" href={`/hub/parcels/${parcel.id}/waybill`}>Print waybill</Button>}
      />

      <div className="grid gap-6 xl:grid-cols-3">
        <div className="space-y-6 xl:col-span-2">
          <Card title="Parcel">
            <dl className="divide-y divide-gray-100 dark:divide-gray-800">
              <Line label="Status"><StatusBadge status={parcel.status} label={parcel.status_label} /></Line>
              <Line label="Held by">{parcel.custodian}</Line>
              <Line label="COD to collect">{formatMoney(parcel.cod_amount)}</Line>
              <Line label="Customer">{parcel.customer ? `${parcel.customer.name} · ${parcel.customer.phone ?? ''}` : null}</Line>
              <Line label="Deliver to">{[waybill.dropoff?.street, waybill.dropoff?.barangay, waybill.dropoff?.city].filter(Boolean).join(', ')}</Line>
              <Line label="Pick up from">{[waybill.pickup?.name, waybill.pickup?.barangay].filter(Boolean).join(' · ')}</Line>
              <Line label="Pickup partner">{parcel.pickup_partner}</Line>
              <Line label="Delivery partner">{parcel.partner}</Line>
            </dl>
          </Card>

          <Card title="Custody history" description="Every handover, recorded by QR scan">
            {parcel.custody.length ? (
              <ol className="space-y-3 text-sm">
                {parcel.custody.map((transfer) => (
                  <li key={transfer.id} className="rounded-lg border border-gray-100 p-3 dark:border-gray-800">
                    <p className="font-medium text-gray-800 dark:text-white/90">{transfer.stage_label}</p>
                    <p className="text-gray-500">{transfer.from ?? '—'} → {transfer.to ?? '—'}</p>
                    <p className="text-xs text-gray-400">{formatDateTime(transfer.scanned_at)} · {transfer.method === 'scan' ? 'QR scan' : 'Manual code'} by {transfer.by ?? 'system'}</p>
                  </li>
                ))}
              </ol>
            ) : (
              <p className="text-sm text-gray-500">Still with the seller. The first scan happens when the pickup rider collects it.</p>
            )}
          </Card>

          <Card title="Status history">
            <ol className="space-y-2 text-sm">
              {parcel.history.map((entry) => (
                <li key={entry.id} className="flex flex-wrap justify-between gap-2">
                  <span><span className="font-medium text-gray-800 dark:text-white/90">{entry.label ?? entry.to}</span>{entry.note && <span className="text-gray-500"> — {entry.note}</span>}</span>
                  <span className="text-xs text-gray-400">{formatDateTime(entry.created_at)}{entry.user ? ` · ${entry.user}` : ''}</span>
                </li>
              ))}
            </ol>
          </Card>
        </div>

        <div className="space-y-6">
          {pickup && (
            <Card title="Pickup">
              <p className="text-sm text-gray-600 dark:text-gray-400">
                {pickup.partner
                  ? pickup.rider
                    ? `${pickup.rider} (${pickup.partner}) is assigned to collect this parcel from the seller.`
                    : `Waiting for ${pickup.partner} to assign a pickup rider.`
                  : 'No logistics partner covers the pickup address yet. An administrator must route it.'}
              </p>
              <p className="mt-2 text-xs text-gray-500">Pickup riders are assigned by the logistics partner, not by the facility.</p>
            </Card>
          )}
          {dispatch && <HubDispatch parcelId={parcel.id} dispatch={dispatch} />}
          {canReturn && <ReturnToSeller parcelId={parcel.id} />}
          <Card title="Waybill QR">
            <div className="flex flex-col items-center gap-2">
              <WaybillQr value={waybill.qr} size={180} />
              <span className="font-mono text-xs text-gray-500">{parcel.tracking_number}</span>
            </div>
          </Card>
          <Card title="Riders">
            {parcel.assignments.length ? (
              <ul className="space-y-2 text-sm">
                {parcel.assignments.map((assignment) => (
                  <li key={assignment.id} className="flex justify-between gap-2">
                    <span><span className="block text-gray-800 capitalize dark:text-white/90">{assignment.type}: {assignment.rider}</span><span className="text-xs text-gray-500">{assignment.partner}</span></span>
                    <StatusBadge status={assignment.status} />
                  </li>
                ))}
              </ul>
            ) : (
              <p className="text-sm text-gray-500">No rider assigned yet.</p>
            )}
          </Card>
          <Link href="/hub/parcels" className="text-sm text-brand-600">← All parcels</Link>
        </div>
      </div>
    </HubLayout>
  );
}
