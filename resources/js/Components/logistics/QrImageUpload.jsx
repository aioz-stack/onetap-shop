import QrScannerLib from 'qr-scanner';
import { useEffect, useRef, useState } from 'react';
import { Button, Spinner } from '../ui';

export const QR_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const EXTENSIONS = /\.(jpe?g|png|webp)$/i;
const MAX_BYTES = 10 * 1024 * 1024;

/**
 * Pick a photo or screenshot of a waybill and read its QR code in the browser. The decoded text goes to
 * onResult and is then checked by the server exactly like a camera scan; the image itself proves nothing.
 */
export default function QrImageUpload({ disabled = false, onResult }) {
  const input = useRef(null);
  const [file, setFile] = useState(null);
  const [thumb, setThumb] = useState(null);
  const [reading, setReading] = useState(false);
  const [error, setError] = useState(null);

  useEffect(() => () => thumb && URL.revokeObjectURL(thumb), [thumb]);

  const read = async (picked) => {
    setError(null);

    if (!picked) {
      return;
    }

    if (!QR_IMAGE_TYPES.includes(picked.type) && !EXTENSIONS.test(picked.name)) {
      setError('Upload a JPG, JPEG, PNG or WEBP image of the waybill QR code.');
      return;
    }

    if (picked.size > MAX_BYTES) {
      setError('This image is larger than 10 MB. Take a closer photo of just the QR code and try again.');
      return;
    }

    setFile(picked);
    setThumb(URL.createObjectURL(picked));
    setReading(true);

    try {
      const result = await QrScannerLib.scanImage(picked, { returnDetailedScanResult: true, alsoTryWithoutScanRegion: true });
      onResult(result.data);
    } catch {
      setError('No QR code could be read from this image. Use a sharp, well-lit photo where the whole code is visible, then try again.');
    } finally {
      setReading(false);
      if (input.current) {
        input.current.value = '';
      }
    }
  };

  return (
    <div className="rounded-xl border border-dashed border-gray-300 p-4 text-center dark:border-gray-700">
      <input
        ref={input}
        type="file"
        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
        className="sr-only"
        id="qr-image-upload"
        disabled={disabled || reading}
        onChange={(event) => read(event.target.files?.[0])}
      />
      {thumb && <img src={thumb} alt="Uploaded waybill" className="mx-auto mb-3 max-h-48 rounded-lg object-contain" />}
      {reading ? (
        <p className="flex items-center justify-center gap-2 text-sm text-gray-600 dark:text-gray-400" role="status">
          <Spinner className="h-4 w-4" /> Reading the QR code…
        </p>
      ) : (
        <>
          <Button type="button" variant={file ? 'secondary' : 'primary'} disabled={disabled} onClick={() => input.current?.click()}>
            {file ? 'Choose another image' : 'Upload QR code image'}
          </Button>
          <p className="mt-2 text-xs text-gray-500">JPG, JPEG, PNG or WEBP, up to 10 MB.</p>
        </>
      )}
      {error && (
        <p role="alert" className="mt-3 text-sm text-error-600 dark:text-error-400">
          {error}
        </p>
      )}
    </div>
  );
}
