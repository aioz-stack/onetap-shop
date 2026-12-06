import { Head, Link } from '@inertiajs/react';
import { formatDateTime, formatMoney, headline } from '../../lib/format';

/**
 * Printable COD remittance receipt (rider → partner, or partner → Onetap).
 */
export default function RemittanceReceipt({ receipt, backHref }) {
  const differs = Number(receipt.discrepancy) !== 0;

  return (
    <div className="min-h-screen bg-gray-100 p-4 print:bg-white print:p-0">
      <Head title={`Receipt ${receipt.reference}`} />
      <div className="mx-auto mb-4 flex max-w-2xl items-center justify-between print:hidden">
        <Link href={backHref} className="text-sm font-medium text-brand-600">← Back</Link>
        <button type="button" onClick={() => window.print()} className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">Print receipt</button>
      </div>

      <article className="mx-auto max-w-2xl rounded-xl bg-white p-6 text-gray-800 shadow-sm print:shadow-none">
        <header className="flex items-start justify-between gap-4 border-b border-gray-200 pb-4">
          <div>
            <p className="text-lg font-bold">Onetap</p>
            <p className="text-sm text-gray-500">{receipt.title}</p>
          </div>
          <div className="text-right">
            <p className="font-mono text-sm font-semibold">{receipt.reference}</p>
            <p className="text-xs text-gray-500">{headline(receipt.status)}</p>
          </div>
        </header>

        <dl className="grid grid-cols-2 gap-x-6 gap-y-2 py-4 text-sm">
          <dt className="text-gray-500">From</dt><dd className="text-right">{receipt.from}</dd>
          <dt className="text-gray-500">Received by</dt><dd className="text-right">{receipt.to}{receipt.confirmed_by ? ` · ${receipt.confirmed_by}` : ''}</dd>
          <dt className="text-gray-500">Submitted</dt><dd className="text-right">{formatDateTime(receipt.submitted_at)}</dd>
          <dt className="text-gray-500">Confirmed</dt><dd className="text-right">{receipt.confirmed_at ? formatDateTime(receipt.confirmed_at) : 'Not yet'}</dd>
          <dt className="text-gray-500">Expected</dt><dd className="text-right">{formatMoney(receipt.expected_amount)}</dd>
          <dt className="text-gray-500">Amount</dt><dd className="text-right font-semibold">{formatMoney(receipt.remitted_amount)}</dd>
          {differs && (<><dt className="text-error-600">Difference</dt><dd className="text-right text-error-600">{formatMoney(receipt.discrepancy)}</dd></>)}
        </dl>

        <table className="w-full border-t border-gray-200 text-sm">
          <thead>
            <tr className="text-left text-xs text-gray-500">
              <th className="py-2 font-medium">Waybill</th>
              <th className="py-2 font-medium">Order</th>
              <th className="py-2 text-right font-medium">COD due</th>
              <th className="py-2 text-right font-medium">Collected</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {receipt.items.map((item) => (
              <tr key={item.id}>
                <td className="py-1.5 font-mono text-xs">{item.tracking_number}</td>
                <td className="py-1.5">{item.order_number}</td>
                <td className="py-1.5 text-right">{formatMoney(item.amount_due)}</td>
                <td className="py-1.5 text-right">{formatMoney(item.amount_collected)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </article>
    </div>
  );
}
