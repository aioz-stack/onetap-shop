import { usePage } from '@inertiajs/react';
import { FormField, Select, TextInput } from '../ui';

/**
 * The delivery-area part of every address form: Onetap only serves Tuguegarao City.
 * Region, province and city are fixed (shown read-only); the barangay is picked from the official list.
 * The list and fixed values come from the server (`serviceLocation` shared prop), which also enforces them.
 */
export default function LocationFields({ data, setData, errors = {}, prefix = '', disabled = false, className = '' }) {
  const location = usePage().props.serviceLocation;
  const barangay = `${prefix}barangay`;

  return (
    <>
      <FormField label="Barangay" required error={errors[barangay]} className={className}>
        {(id) => (
          <Select
            id={id}
            name={barangay}
            required
            disabled={disabled}
            value={data[barangay] ?? ''}
            error={errors[barangay]}
            placeholder="Select Barangay"
            options={location.barangays.map((name) => ({ value: name, label: name }))}
            onChange={(event) => setData(barangay, event.target.value)}
          />
        )}
      </FormField>
      <FormField label="City / municipality">{(id) => <TextInput id={id} value={location.city} readOnly disabled />}</FormField>
      <FormField label="Province">{(id) => <TextInput id={id} value={location.province} readOnly disabled />}</FormField>
      <FormField label="Region">{(id) => <TextInput id={id} value={location.region} readOnly disabled />}</FormField>
    </>
  );
}

/**
 * The fixed region/province/city values, keyed for a form (e.g. prefix "pickup_").
 */
export function fixedLocation(location, prefix = '') {
  return { [`${prefix}region`]: location.region, [`${prefix}province`]: location.province, [`${prefix}city`]: location.city };
}

/**
 * Client-side guard: returns true (and shows the error) when no barangay is selected.
 * The server checks the same rule, so this only saves a round trip.
 */
export function missingBarangay(form, prefix = '') {
  const key = `${prefix}barangay`;

  if (form.data[key]) {
    return false;
  }

  form.setError(key, 'Select your barangay.');

  return true;
}
