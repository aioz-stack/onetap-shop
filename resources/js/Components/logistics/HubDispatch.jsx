import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Card, Select, TextInput } from '../ui';

/**
 * Sorting-facility dispatch: choose the pickup or delivery rider (covering partners first), or take the job back.
 */
export default function HubDispatch({ parcelId, dispatch }) {
  const form = useForm({ rider_id: '' });
  const [reason, setReason] = useState('');
  const isPickup = dispatch.type === 'pickup';
  const options = dispatch.riders.map((rider) => ({
    value: String(rider.id),
    label: `${rider.name} · ${rider.partner}${rider.covers ? ' · covers area' : ''}${rider.online ? ' · online' : ''} · ${rider.open_jobs} open`,
  }));

  return (
    <Card title={isPickup ? 'Pickup rider' : 'Delivery partner and rider'} description={isPickup ? 'Collects the parcel at the seller and brings it here.' : 'Riders of partners covering the destination are listed first.'}>
      <form
        className="space-y-3"
        onSubmit={(event) => {
          event.preventDefault();
          form.post(dispatch.url, { preserveScroll: true, onSuccess: () => form.reset() });
        }}
      >
        <Select aria-label="Rider" value={form.data.rider_id} onChange={(event) => form.setData('rider_id', event.target.value)} options={options} placeholder="Choose a rider" />
        {form.errors.rider_id && <p className="text-sm text-error-600">{form.errors.rider_id}</p>}
        <Button type="submit" disabled={!form.data.rider_id || form.processing} className="w-full">{dispatch.can_unassign ? 'Reassign' : 'Assign'} rider</Button>
      </form>

      {dispatch.can_unassign && (
        <form
          className="mt-4 space-y-2 border-t border-gray-100 pt-4 dark:border-gray-800"
          onSubmit={(event) => {
            event.preventDefault();
            router.post(`/hub/parcels/${parcelId}/unassign`, { reason }, { preserveScroll: true, onSuccess: () => setReason('') });
          }}
        >
          <TextInput aria-label="Reason" value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Reason for removing the rider" />
          <Button type="submit" variant="secondary" disabled={!reason.trim()} className="w-full">Remove rider</Button>
        </form>
      )}
    </Card>
  );
}
