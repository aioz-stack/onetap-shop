import QrScannerLib from 'qr-scanner';
import { useEffect, useRef, useState } from 'react';

/**
 * Camera QR scanner. Calls onResult(text) once per distinct code; pause it by passing active={false}.
 * Cameras need HTTPS (or localhost); when unavailable the parent's manual entry still works.
 */
export default function QrScanner({ active = true, onResult }) {
  const video = useRef(null);
  const scanner = useRef(null);
  const last = useRef({ text: null, at: 0 });
  const callback = useRef(onResult);
  const [error, setError] = useState(null);

  callback.current = onResult;

  useEffect(() => {
    if (!video.current) {
      return undefined;
    }

    const instance = new QrScannerLib(
      video.current,
      (result) => {
        const now = Date.now();
        // Ignore the same code for 3 seconds so one label is not submitted repeatedly.
        if (result.data === last.current.text && now - last.current.at < 3000) {
          return;
        }
        last.current = { text: result.data, at: now };
        callback.current(result.data);
      },
      { returnDetailedScanResult: true, highlightScanRegion: true, highlightCodeOutline: true, preferredCamera: 'environment' },
    );
    scanner.current = instance;

    return () => {
      instance.destroy();
      scanner.current = null;
    };
  }, []);

  useEffect(() => {
    const instance = scanner.current;
    if (!instance) {
      return;
    }

    if (active) {
      instance.start().then(() => setError(null)).catch(() => setError('Camera unavailable. Allow camera access (HTTPS is required on phones) or type the code below.'));
    } else {
      instance.stop();
    }
  }, [active]);

  return (
    <div>
      <div className="relative overflow-hidden rounded-xl bg-black">
        <video ref={video} className="aspect-square w-full object-cover" muted playsInline />
        {!active && <div className="absolute inset-0 flex items-center justify-center bg-black/60 text-sm text-white">Scanner paused</div>}
      </div>
      {error && <p className="mt-2 text-sm text-error-600">{error}</p>}
    </div>
  );
}
