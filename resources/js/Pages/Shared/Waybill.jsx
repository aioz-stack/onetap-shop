import { Head, Link } from '@inertiajs/react';
import WaybillQr from '../../Components/store/WaybillQr';
import { formatDateTime, formatMoney } from '../../lib/format';

function Address({ title, data, nameKey }) {
  return (
    <div className="border-t border-black/70 p-3">
      <p className="text-[10px] font-semibold tracking-wider uppercase">{title}</p>
      <p className="mt-1 text-sm font-semibold">{data?.[nameKey] ?? '—'}</p>
      {data?.phone && <p className="text-xs">{data.phone}</p>}
      <p className="text-xs leading-snug">{[data?.street, data?.barangay, data?.city, data?.province].filter(Boolean).join(', ')}</p>
    </div>
  );
}

/**
 * Printable A6 waybill. The QR code is the parcel's one identifier for every custody scan.
 */
export default function Waybill({ waybill, backHref }) {
  const hasCod = Number(waybill.cod_amount) > 0;

  return (
    <div className="min-h-screen bg-gray-100 p-4 print:bg-white print:p-0">
      <Head title={`Waybill ${waybill.tracking_number}`} />
      <div className="mx-auto mb-4 flex max-w-[420px] items-center justify-between print:hidden">
        <Link href={backHref} className="text-sm font-medium text-brand-600">← Back</Link>
        <button type="button" onClick={() => window.print()} className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">Print waybill</button>
      </div>

      <article className="mx-auto w-full max-w-[420px] border-2 border-black bg-white text-black print:max-w-none print:border-black">
        <header className="flex items-center justify-between p-3">
          <div>
            <p className="text-lg font-bold">Onetap</p>
            <p className="text-[10px] tracking-wider uppercase">Waybill{waybill.facility ? ` · via ${waybill.facility.code}` : ''}</p>
          </div>
          <div className="text-right">
            <p className="font-mono text-sm font-bold">{waybill.tracking_number}</p>
            <p className="text-xs">Order {waybill.order_number}</p>
            <p className="text-[10px]">{waybill.reference}</p>
          </div>
        </header>

        <div className="flex items-center gap-3 border-t border-black/70 p-3">
          <WaybillQr value={waybill.qr} size={150} />
          <div className="min-w-0 flex-1">
            <p className="text-[10px] font-semibold tracking-wider uppercase">{hasCod ? 'Collect on delivery' : 'Prepaid'}</p>
            <p className="text-2xl font-bold">{hasCod ? formatMoney(waybill.cod_amount) : 'No cash to collect'}</p>
            <p className="mt-2 text-[10px] leading-snug">Scan this code at every handover: seller → pickup rider → sorting facility → delivery rider.</p>
          </div>
        </div>

        <Address title="Deliver to" data={waybill.dropoff} nameKey="recipient_name" />
        <Address title="From (pickup)" data={waybill.pickup} nameKey="name" />

        <div className="border-t border-black/70 p-3">
          <p className="text-[10px] font-semibold tracking-wider uppercase">Contents</p>
          <ul className="mt-1 text-xs">
            {waybill.items.map((item, index) => (
              <li key={index}>{item.quantity} × {item.name}{item.variation ? ` (${item.variation})` : ''}</li>
            ))}
          </ul>
          {waybill.notes && <p className="mt-2 text-xs"><span className="font-semibold">Instructions:</span> {waybill.notes}</p>}
        </div>
        <footer className="border-t border-black/70 px-3 py-2 text-[10px]">Created {formatDateTime(waybill.created_at)}</footer>
      </article>
    </div>
  );
}
