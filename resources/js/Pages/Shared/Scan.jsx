import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import QrImageUpload from '../../Components/logistics/QrImageUpload';
import QrScanner from '../../Components/logistics/QrScanner';
import { Button, Card, Spinner, TextInput } from '../../Components/ui';
import HubLayout from '../../Layouts/HubLayout';
import RiderLayout from '../../Layouts/RiderLayout';
import { formatDateTime, formatMoney } from '../../lib/format';

const METHOD_LABELS = { scan: 'Camera scan', upload: 'Uploaded QR image', manual: 'Typed code' };

function currentPosition() {
  return new Promise((resolve) => {
    if (!navigator.geolocation) {
      resolve({});
      return;
    }
    navigator.geolocation.getCurrentPosition(
      (position) => resolve({ lat: position.coords.latitude.toFixed(7), lng: position.coords.longitude.toFixed(7) }),
      () => resolve({}),
      { timeout: 5000, maximumAge: 60000 },
    );
  });
}

function Row({ label, children }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="shrink-0 text-gray-500">{label}</dt>
      <dd className="text-right text-gray-800 dark:text-white/90">{children ?? '—'}</dd>
    </div>
  );
}

/**
 * Scan a waybill, see what the handover will do, then confirm it. Riders and facility staff.
 * Camera scan and image upload only differ in how the code is captured: both send the decoded code
 * to the same server preview and confirmation, which check the order, the stage and the assignment.
 */
export default function Scan({ panel }) {
  const Layout = panel === 'hub' ? HubLayout : RiderLayout;
  const base = `/${panel}/scan`;
  const [mode, setMode] = useState('scan');
  const [manual, setManual] = useState('');
  const [preview, setPreview] = useState(null);
  const [done, setDone] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);

  const reset = () => {
    setPreview(null);
    setError(null);
    setDone(null);
  };

  const lookUp = (code, how) => {
    if (busy || preview) {
      return;
    }
    setBusy(true);
    setError(null);
    setDone(null);
    axios
      .post(`${base}/preview`, { code, method: how })
      .then(({ data }) => setPreview(data))
      .catch((failure) => setError(failure.response?.data?.errors?.code?.[0] ?? failure.response?.data?.message ?? 'This code could not be checked. Check your connection and try again.'))
      .finally(() => setBusy(false));
  };

  const confirm = async () => {
    setBusy(true);
    const location = await currentPosition();
    const confirmed = preview;
    router.post(base, { code: confirmed.code, method: confirmed.method, ...location }, {
      preserveScroll: true,
      onSuccess: () => {
        setDone({ ...confirmed, at: new Date().toISOString() });
        setPreview(null);
        setManual('');
      },
      onError: (errors) => {
        setError(errors.code ?? 'The handover was not recorded. Try again.');
        setPreview(null);
      },
      onFinish: () => setBusy(false),
    });
  };

  const manualCode = manual.trim();
  const isPickup = preview?.action.stage === 'picked_up';
  const capturing = !preview && !done;

  return (
    <Layout title="Scan waybill">
      <Head title="Scan waybill" />
      <div className={panel === 'hub' ? 'mx-auto max-w-xl' : ''}>
        <h1 className="mb-1 text-lg font-semibold text-gray-800 dark:text-white/90">Scan waybill</h1>
        <p className="mb-4 text-sm text-gray-500">
          {panel === 'hub' ? 'Scan parcels arriving from pickup riders, and returns from delivery riders.' : 'Scan or upload the waybill QR code when you collect a parcel from a seller or the sorting facility.'}
        </p>

        {capturing && (
          <>
            <div role="tablist" aria-label="How to read the QR code" className="mb-3 grid grid-cols-2 gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/5">
              {[
                ['scan', 'Scan QR Code'],
                ['upload', 'Upload QR Code'],
              ].map(([key, label]) => (
                <button
                  key={key}
                  type="button"
                  role="tab"
                  aria-selected={mode === key}
                  onClick={() => {
                    setMode(key);
                    setError(null);
                  }}
                  className={`rounded-lg px-3 py-2 text-sm font-medium transition ${mode === key ? 'bg-white text-brand-700 shadow-sm dark:bg-gray-900 dark:text-brand-400' : 'text-gray-600 dark:text-gray-400'}`}
                >
                  {label}
                </button>
              ))}
            </div>

            {/* Only the visible option runs: the camera is released while uploading. */}
            {mode === 'scan' ? <QrScanner active={!busy} onResult={(text) => lookUp(text, 'scan')} /> : <QrImageUpload disabled={busy} onResult={(text) => lookUp(text, 'upload')} />}

            {busy && (
              <p className="mt-3 flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400" role="status">
                <Spinner className="h-4 w-4" /> Checking the waybill…
              </p>
            )}

            <form
              className="mt-4 flex gap-2"
              onSubmit={(event) => {
                event.preventDefault();
                if (manualCode) {
                  lookUp(manualCode, 'manual');
                }
              }}
            >
              <TextInput aria-label="Waybill code" value={manual} onChange={(event) => setManual(event.target.value)} placeholder="Can't scan? Type or paste the waybill code" className="flex-1" />
              <Button type="submit" variant="secondary" disabled={!manualCode || busy}>Check</Button>
            </form>
          </>
        )}

        {error && (
          <div role="alert" className="mt-4 rounded-xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-400">
            <p>{error}</p>
            {!capturing && (
              <button type="button" className="mt-2 font-medium underline" onClick={reset}>
                Try again
              </button>
            )}
          </div>
        )}

        {preview && (
          <Card className="mt-4" title={isPickup ? 'Confirm parcel pickup' : `Confirm: ${preview.action.label}`} description={`Read by ${METHOD_LABELS[preview.method] ?? 'scan'} · checked by Onetap`}>
            <dl className="space-y-1.5 text-sm">
              <Row label="Order ID">{preview.parcel.reference}</Row>
              <Row label="Tracking no.">
                <span className="font-mono">{preview.parcel.tracking_number}</span>
              </Row>
              {isPickup ? (
                <>
                  <Row label="Seller">
                    {preview.parcel.seller?.name}
                    {preview.parcel.seller?.phone && <span className="block text-xs text-gray-500">{preview.parcel.seller.phone}</span>}
                  </Row>
                  <Row label="Pickup address">{preview.parcel.pickup_address}</Row>
                </>
              ) : (
                <>
                  <Row label="From">{preview.action.from}</Row>
                  <Row label="To">{preview.action.to}</Row>
                  <Row label="Seller">{preview.parcel.shop}</Row>
                </>
              )}
              <Row label="Deliver to">{[preview.parcel.recipient, preview.parcel.barangay].filter(Boolean).join(' · ')}</Row>
              <Row label="COD">{formatMoney(preview.parcel.cod_amount)}</Row>
            </dl>

            {preview.parcel.items?.length > 0 && (
              <div className="mt-3 rounded-lg bg-gray-50 px-3 py-2 text-sm dark:bg-white/5">
                <p className="mb-1 text-xs font-medium uppercase tracking-wide text-gray-500">Parcel contents</p>
                <ul className="space-y-0.5">
                  {preview.parcel.items.map((item, index) => (
                    <li key={index}>
                      {item.quantity}× {item.name}
                      {item.variation && item.variation !== 'Default' && <span className="text-gray-500"> ({item.variation})</span>}
                    </li>
                  ))}
                </ul>
              </div>
            )}

            <p className="mt-3 text-xs text-gray-500">
              {isPickup ? 'Check that the parcel and items match before confirming. This records the pickup under your account with the exact time.' : 'Check the parcel and its label before confirming. This records the handover with the time and your account.'}
            </p>
            <div className="mt-4 flex gap-2">
              <Button onClick={confirm} loading={busy} disabled={busy} className="flex-1">
                {isPickup ? 'Confirm Parcel Pickup' : 'Confirm handover'}
              </Button>
              <Button variant="secondary" onClick={reset} disabled={busy}>
                Cancel
              </Button>
            </div>
          </Card>
        )}

        {done && (
          <Card className="mt-4">
            <div role="status" className="text-sm">
              <p className="text-base font-semibold text-success-700 dark:text-success-500">{done.action.stage === 'picked_up' ? 'Parcel picked up' : `${done.action.label}: recorded`}</p>
              <p className="mt-1 text-gray-600 dark:text-gray-400">
                <span className="font-mono">{done.parcel.tracking_number}</span> · {done.parcel.reference}
              </p>
              <p className="mt-1 text-gray-600 dark:text-gray-400">
                {formatDateTime(done.at)} · {METHOD_LABELS[done.method]}
              </p>
              {done.action.stage === 'picked_up' && <p className="mt-2 text-gray-600 dark:text-gray-400">Bring it to the sorting facility. Staff will scan it in.</p>}
            </div>
            <Button className="mt-4 w-full" variant="secondary" onClick={reset}>
              Scan another parcel
            </Button>
          </Card>
        )}
      </div>
    </Layout>
  );
}
