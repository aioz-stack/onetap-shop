import QRCode from 'qrcode';
import { useEffect, useState } from 'react';

/**
 * Renders the waybill QR code as an inline SVG (crisp when printed).
 */
export default function WaybillQr({ value, size = 180, className = '' }) {
  const [svg, setSvg] = useState('');

  useEffect(() => {
    let cancelled = false;
    QRCode.toString(value, { type: 'svg', margin: 1, errorCorrectionLevel: 'M', width: size })
      .then((markup) => !cancelled && setSvg(markup))
      .catch(() => !cancelled && setSvg(''));

    return () => {
      cancelled = true;
    };
  }, [value, size]);

  if (!svg) {
    return <div style={{ width: size, height: size }} className={`animate-pulse rounded bg-gray-100 ${className}`} aria-label="Generating QR code" />;
  }

  return <div role="img" aria-label="Waybill QR code" style={{ width: size, height: size }} className={className} dangerouslySetInnerHTML={{ __html: svg }} />;
}
