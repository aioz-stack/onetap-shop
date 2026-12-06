<?php

namespace App\Services\Logistics;

use App\Enums\AssignmentStatus;
use App\Enums\AssignmentType;
use App\Enums\RiderStatus;
use App\Enums\RoleName;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\DeliveryAssignment;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Models\SortingFacility;
use App\Models\User;
use App\Services\Administration\AuditLogger;
use App\Services\Communication\Notifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Parcel custody: every handover of a hub-flow parcel happens here, by scanning its waybill QR code.
 *
 *   seller  → pickup rider    (rider scans at the shop)              Picked Up by Rider
 *   rider   → facility        (facility staff scan on arrival)       Received at Sorting Facility
 *   facility→ delivery rider  (assigned rider scans at the facility) Assigned to Delivery Rider
 *   rider   → facility        (failed / refused parcels come back)   Returned to Sorting Facility
 *
 * A scan is checked against the code's secret token, the parcel's current custodian, the stage it is in
 * and the scanning account. It runs on a locked row, so a repeated or concurrent scan is rejected rather
 * than recorded twice, and a parcel can never have two custodians.
 */
class CustodyService
{
    /** Capture methods recorded on each transfer: camera scan, uploaded QR image, typed code. */
    public const METHODS = ['scan', 'upload', 'manual'];

    public function __construct(private ShipmentStatusService $statuses, private AuditLogger $auditLogger) {}

    /**
     * Find the parcel a scanned code belongs to. Rejects anything that is not a genuine Onetap waybill.
     *
     * @throws ValidationException
     */
    public function resolve(string $code): Shipment
    {
        $code = trim($code);

        if (! str_starts_with($code, Shipment::QR_PREFIX)) {
            throw ValidationException::withMessages(['code' => 'This is not an Onetap waybill QR code.']);
        }

        [$tracking, $token] = array_pad(explode(':', substr($code, strlen(Shipment::QR_PREFIX)), 2), 2, '');
        $shipment = $tracking !== '' ? Shipment::query()->where('tracking_number', $tracking)->first() : null;

        if (! $shipment || ! $shipment->waybill_token || ! hash_equals($shipment->waybill_token, $token)) {
            throw ValidationException::withMessages(['code' => 'Invalid waybill code. Check that you are scanning the label on the parcel.']);
        }

        if (! $shipment->isHubFlow()) {
            throw ValidationException::withMessages(['code' => "{$shipment->tracking_number} is delivered directly by its logistics partner and is not scanned through a facility."]);
        }

        return $shipment;
    }

    /**
     * What this account's scan of the parcel would do, for the confirmation step. Throws when the scan is not allowed.
     *
     * @return array{stage: ShipmentStatus, to: Model, assignment: ?DeliveryAssignment}
     *
     * @throws ValidationException
     */
    public function plan(Shipment $shipment, User $actor): array
    {
        $status = $shipment->status;

        // A waybill of a cancelled or closed order is no longer valid, whatever stage the parcel shows.
        $orderStatus = $shipment->sellerOrder?->status;
        $this->deny(in_array($orderStatus, [SellerOrderStatus::Cancelled, SellerOrderStatus::Refunded], true), "This waybill is no longer valid: order {$shipment->sellerOrder?->reference} was {$orderStatus?->label()}.");
        $rider = $actor->riderProfile;
        $atFacility = $this->worksAt($actor, $shipment->sortingFacility);

        $openJob = fn (AssignmentType $type) => $rider
            ? $shipment->assignments()->where('rider_profile_id', $rider->id)->where('type', $type)->whereIn('status', [AssignmentStatus::Assigned, AssignmentStatus::Accepted])->latest('id')->first()
            : null;

        // Already holding it: a second scan is a duplicate, never a new handover.
        if ($this->holds($shipment, $rider, $atFacility ? $shipment->sortingFacility : null) && ! in_array($status, [ShipmentStatus::DeliveryAttempted, ShipmentStatus::CustomerUnavailable, ShipmentStatus::FailedDelivery, ShipmentStatus::Refused, ShipmentStatus::WithDeliveryRider], true)) {
            throw ValidationException::withMessages(['code' => "{$shipment->tracking_number} is already in your custody ({$status->label()})."]);
        }

        if ($status === ShipmentStatus::PickupAssigned) {
            $job = $openJob(AssignmentType::Pickup);
            $this->deny(! $rider, 'Only the assigned pickup rider can collect this parcel from the seller.');
            $this->deny(! $job, "{$shipment->tracking_number} is assigned to another pickup rider. Only the assigned rider can collect it.");
            // The assignment must still be valid: an active rider of the partner the pickup request belongs to.
            $this->deny($rider->status !== RiderStatus::Active, 'Your rider account is not active, so you cannot confirm pickups.');
            $this->deny($rider->logistics_partner_id !== $shipment->pickup_partner_id, "{$shipment->tracking_number} now belongs to another logistics partner. Ask your logistics admin.");

            return ['stage' => ShipmentStatus::PickedUp, 'to' => $rider, 'assignment' => $job];
        }

        if ($status === ShipmentStatus::PickedUp) {
            $this->deny(! $atFacility, "{$shipment->tracking_number} must be received by staff of {$shipment->sortingFacility?->name}.");

            return ['stage' => ShipmentStatus::ReceivedAtFacility, 'to' => $shipment->sortingFacility, 'assignment' => null];
        }

        if ($status === ShipmentStatus::DeliveryAssigned) {
            $job = $openJob(AssignmentType::Delivery);
            $this->deny(! $job, "{$shipment->tracking_number} is assigned to another delivery rider. Only the assigned rider can take it out.");

            return ['stage' => ShipmentStatus::WithDeliveryRider, 'to' => $rider, 'assignment' => $job];
        }

        if (in_array($status, [ShipmentStatus::WithDeliveryRider, ShipmentStatus::DeliveryAttempted, ShipmentStatus::CustomerUnavailable, ShipmentStatus::FailedDelivery, ShipmentStatus::Refused], true)) {
            $this->deny(! $atFacility, $rider && $this->holds($shipment, $rider, null)
                ? "{$shipment->tracking_number} is already in your custody ({$status->label()})."
                : "{$shipment->tracking_number} is with a delivery rider; only facility staff can scan it back in.");

            return ['stage' => ShipmentStatus::ReturnedToFacility, 'to' => $shipment->sortingFacility, 'assignment' => null];
        }

        $hint = match ($status) {
            ShipmentStatus::PendingPickup => 'No pickup rider has been assigned yet. Only the logistics admin can assign one.',
            ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility => 'It is in the facility and has not been assigned to a delivery rider yet.',
            default => 'No handover is expected at this stage.',
        };

        throw ValidationException::withMessages(['code' => "{$shipment->tracking_number} is {$status->label()}. {$hint}"]);
    }

    /**
     * Confirm a scanned handover: move custody, advance the status, and record who, when and where.
     *
     * @param  array{lat?: float|string|null, lng?: float|string|null}  $location
     *
     * @throws ValidationException
     */
    public function scan(string $code, User $actor, string $method = 'scan', array $location = []): Shipment
    {
        $shipment = $this->resolve($code);

        $result = DB::transaction(function () use ($shipment, $actor, $method, $location) {
            /** @var Shipment $locked */
            $locked = Shipment::query()->lockForUpdate()->with('sortingFacility')->findOrFail($shipment->id);
            $plan = $this->plan($locked, $actor);
            $from = $locked->custodian;
            $stage = $plan['stage'];
            $to = $plan['to'];

            $transfer = ParcelCustodyTransfer::query()->create([
                'shipment_id' => $locked->id,
                'stage' => $stage->value,
                'from_custodian_type' => $from?->getMorphClass(),
                'from_custodian_id' => $from?->getKey(),
                'to_custodian_type' => $to->getMorphClass(),
                'to_custodian_id' => $to->getKey(),
                'scanned_by' => $actor->id,
                // How the code was captured: camera scan, uploaded image, or typed. All pass the same checks.
                'method' => in_array($method, self::METHODS, true) ? $method : 'scan',
                'lat' => $location['lat'] ?? null,
                'lng' => $location['lng'] ?? null,
                'scanned_at' => now(),
            ]);

            $locked->forceFill(['custodian_type' => $to->getMorphClass(), 'custodian_id' => $to->getKey()])->save();

            $note = match ($stage) {
                ShipmentStatus::PickedUp => "Collected from the seller by {$actor->name}",
                ShipmentStatus::ReceivedAtFacility => "Received at {$locked->sortingFacility->name} by {$actor->name}",
                ShipmentStatus::WithDeliveryRider => "Taken from {$locked->sortingFacility->name} by delivery rider {$actor->name}",
                ShipmentStatus::ReturnedToFacility => "Returned to {$locked->sortingFacility->name}; received by {$actor->name}",
                default => null,
            };
            $updated = $this->statuses->transition($locked, $stage, $actor, $note, $location);

            // The rider who held the parcel is done once the facility has it; the scanning rider's job is now in progress.
            match ($stage) {
                ShipmentStatus::PickedUp, ShipmentStatus::WithDeliveryRider => $plan['assignment']?->forceFill(['status' => AssignmentStatus::Accepted, 'accepted_at' => now()])->save(),
                ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility => $updated->assignments()->whereIn('status', [AssignmentStatus::Assigned, AssignmentStatus::Accepted])->update(['status' => AssignmentStatus::Completed, 'completed_at' => now()]),
                default => null,
            };

            // Pickup confirmation: who collected it (rider and account), and when.
            if ($stage === ShipmentStatus::PickedUp) {
                $this->auditLogger->log('parcel.pickup_confirmed', $updated, ['status' => ShipmentStatus::PickupAssigned->value], [
                    'status' => ShipmentStatus::PickedUp->value,
                    'rider_profile_id' => $to->getKey(),
                    'assignment_id' => $plan['assignment']?->id,
                    'picked_up_at' => $updated->picked_up_at?->toIso8601String(),
                    'method' => $transfer->method,
                ], $actor);
            }

            $this->auditLogger->log('parcel.custody_transferred', $updated, ['custodian' => $from ? class_basename($from).'#'.$from->getKey() : null], [
                'custodian' => class_basename($to).'#'.$to->getKey(),
                'stage' => $stage->value,
                'transfer_id' => $transfer->id,
                'method' => $transfer->method,
            ], $actor);

            return [$updated, $transfer, $from];
        });

        [$updated, $transfer, $from] = $result;
        app(Notifier::class)->custodyTransferred($updated, $transfer, $from);

        return $updated;
    }

    /**
     * Staff of the facility (or a marketplace administrator) may act for it.
     */
    public function worksAt(User $user, ?SortingFacility $facility): bool
    {
        if (! $facility) {
            return false;
        }

        return $user->hasRole(RoleName::Admin) || $user->sortingFacilities()->whereKey($facility->id)->exists();
    }

    private function holds(Shipment $shipment, ?RiderProfile $rider, ?SortingFacility $facility): bool
    {
        return ($rider && $shipment->custodian_type === $rider->getMorphClass() && (int) $shipment->custodian_id === $rider->id)
            || ($facility && $shipment->custodian_type === $facility->getMorphClass() && (int) $shipment->custodian_id === $facility->id);
    }

    private function deny(bool $condition, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages(['code' => $message]);
        }
    }
}
