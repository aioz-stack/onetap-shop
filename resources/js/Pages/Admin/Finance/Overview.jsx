import { Head, Link } from '@inertiajs/react';
import ApexChart from '../../../Components/ApexChart';
import { icon } from '../../../Components/AppIcon';
import { Card, PageHeader, StatCard } from '../../../Components/ui';
import AdminLayout from '../../../Layouts/AdminLayout';
import { formatMoney, formatNumber } from '../../../lib/format';
import { useTheme } from '../../../lib/ThemeContext';

function MonthlyChart({ monthly }) {
  const { isDark } = useTheme();
  const muted = isDark ? '#98a2b3' : '#667085';

  return (
    <ApexChart
      options={{
        chart: { type: 'bar', height: 280, fontFamily: 'Outfit, sans-serif', toolbar: { show: false }, background: 'transparent' },
        series: [
          { name: 'Commission', data: monthly.map((row) => Number(row.commission)) },
          { name: 'Admin fees (from sellers)', data: monthly.map((row) => Number(row.adminFees)) },
          { name: 'Seller earnings', data: monthly.map((row) => Number(row.sellerEarnings)) },
          { name: 'Logistics fees', data: monthly.map((row) => Number(row.logisticsFees)) },
        ],
        colors: ['#0f9d76', '#2e90fa', '#5ac8a5', '#fb6514'],
        plotOptions: { bar: { columnWidth: '45%', borderRadius: 4 } },
        dataLabels: { enabled: false },
        legend: { position: 'top', horizontalAlign: 'left', labels: { colors: muted } },
        grid: { borderColor: isDark ? '#1d2939' : '#e4e7ec', strokeDashArray: 4 },
        xaxis: { categories: monthly.map((row) => row.label), labels: { style: { colors: muted } }, axisBorder: { show: false }, axisTicks: { show: false } },
        yaxis: { labels: { style: { colors: muted }, formatter: (value) => formatNumber(Math.round(value)) } },
        tooltip: { theme: isDark ? 'dark' : 'light', y: { formatter: (value) => formatMoney(value) } },
      }}
    />
  );
}

export default function Overview({ allTime, thisMonth, monthly, cod }) {
  const cards = [
    { label: 'Total admin revenue', value: formatMoney(allTime.netRevenue), icon: icon('wallet'), tone: 'brand', hint: `Admin fees ${formatMoney(allTime.adminFees)} − platform vouchers ${formatMoney(allTime.platformVouchers)} · ${formatMoney(thisMonth.netRevenue)} this month` },
    { label: 'Gross product sales', value: formatMoney(allTime.productSales), icon: icon('chart'), tone: 'success', hint: `Completed orders · ${formatMoney(allTime.gmv)} incl. rider fees` },
    { label: 'Admin fees collected', value: formatMoney(allTime.adminFees), icon: icon('receipt'), tone: 'brand', hint: 'Deducted from sellers on completed orders' },
    { label: 'Seller earnings', value: formatMoney(allTime.sellerEarnings), icon: icon('store'), tone: 'warning', hint: 'Product sales − admin fees' },
    { label: 'Total COD collected', value: formatMoney(cod.collected), icon: icon('cash'), tone: 'orange', hint: `${formatMoney(cod.collectedToday)} today` },
    { label: 'COD remitted to admin', value: formatMoney(cod.remittedToAdmin), icon: icon('wallet'), tone: 'success', hint: 'Settled cash (not revenue)' },
    { label: 'Outstanding COD', value: formatMoney(cod.outstanding), icon: icon('clipboard'), tone: Number(cod.overdue) > 0 ? 'error' : 'warning', hint: Number(cod.overdue) > 0 ? `${formatMoney(cod.overdue)} overdue` : 'Collected, not yet settled' },
    { label: 'Logistics fees', value: formatMoney(allTime.logisticsFees), icon: icon('truck'), tone: 'orange' },
    { label: 'Refunds', value: formatMoney(allTime.refunds), icon: icon('receipt'), tone: 'error' },
    { label: 'Paid out to sellers', value: formatMoney(allTime.paidOut), icon: icon('cash'), tone: 'gray' },
    { label: 'Payouts awaiting action', value: formatMoney(allTime.pendingPayouts), icon: icon('clipboard'), tone: 'warning' },
  ];

  return (
    <AdminLayout>
      <Head title="Finance" />
      <PageHeader
        title="Finance overview"
        description="Revenue is recognised when a seller order is completed."
        breadcrumbs={[{ label: 'Admin', href: '/admin' }, { label: 'Finance' }]}
      />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {cards.map((card) => (
          <StatCard key={card.label} {...card} />
        ))}
      </div>

      <Card className="mt-6" title="Logistics financial monitoring" description="COD cash moves rider → logistics partner → Onetap the same day. Remittances are settlements, never revenue." actions={<Link href="/admin/finance/cod-remittances" className="text-sm font-medium text-brand-600">COD remittances</Link>}>
        <dl className="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
          {[
            ['COD collected by riders', cod.collected],
            ['COD remitted by riders', cod.remittedByRiders],
            ['COD received by logistics partners', cod.receivedByPartners],
            ['COD remitted by logistics partners', cod.remittedByPartners],
            ['Pending rider remittances', cod.pendingRiderRemittances],
            ['Pending partner remittances', cod.pendingPartnerRemittances],
            ['Overdue with riders', cod.overdueWithRiders],
            ['Overdue with partners', cod.overdueWithPartners],
          ].map(([label, value]) => (
            <div key={label} className="flex justify-between gap-3 border-b border-gray-100 py-1.5 dark:border-gray-800">
              <dt className="text-gray-500">{label}</dt>
              <dd className={`font-medium ${label.startsWith('Overdue') && Number(value) > 0 ? 'text-error-600' : 'text-gray-800 dark:text-white/90'}`}>{formatMoney(value)}</dd>
            </div>
          ))}
        </dl>
        {cod.discrepancies > 0 && <p className="mt-3 text-sm text-error-600">{cod.discrepancies} collection(s) with a COD amount discrepancy.</p>}
      </Card>

      <Card className="mt-6" title="Last 6 months" actions={<Link href="/admin/finance/reports" className="text-sm font-medium text-brand-600">Full report</Link>}>
        <MonthlyChart monthly={monthly} />
      </Card>

      <div className="mt-6 grid gap-4 sm:grid-cols-3">
        {[
          ['Order transaction records', 'Per-order product price, rider fee, COD, admin fee, seller net and remittance status.', '/admin/finance/orders'],
          ['Transactions', 'Every ledger entry, with CSV export.', '/admin/finance/transactions'],
          ['Seller settlements', 'Approve and record seller payouts.', '/admin/finance/withdrawals'],
          ['Rider remittances', 'COD cash handed back by riders.', '/admin/logistics/cod?view=remittances'],
        ].map(([title, text, href]) => (
          <Link key={href} href={href} className="rounded-2xl border border-gray-200 bg-white p-5 transition hover:border-brand-300 dark:border-gray-800 dark:bg-white/[0.03]">
            <p className="font-semibold text-gray-800 dark:text-white/90">{title}</p>
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">{text}</p>
          </Link>
        ))}
      </div>
    </AdminLayout>
  );
}
