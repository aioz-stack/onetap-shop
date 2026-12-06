<?php

namespace App\Services\Logistics;

use App\Enums\AssignmentStatus;
use App\Enums\AssignmentType;
use App\Enums\PartnerStatus;
use App\Enums\RiderAvailability;
use App\Enums\RiderStatus;
use App\Enums\RoleName;
use App\Enums\ShipmentStatus;
use App\Models\DeliveryAssignment;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderProfile;
use App\Models\ServiceArea;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\DeliveryAssigned;
use App\Services\Administration\AuditLogger;
use App\Services\Communication\Notifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sorting-facility dispatch for hub-flow parcels: pick a pickup rider (any partner covering the seller),
 * then, once sorted, a delivery partner and rider (covering the customer). Assigning never moves custody;
 * the rider's QR scan does.
 */
class HubDispatchService
{
    public function __construct(private ShipmentStatusService $statuses, private AuditLogger $auditLogger) {}

    /**
     * Only the logistics admin of the partner the pickup request was routed to may assign, reassign or
     * change its pickup rider, and only to one of that partner's own active riders.
     */
    public function assignPickup(Shipment $shipment, RiderProfile $rider, User $actor): DeliveryAssignment
    {
        $this->authorizePickupAdmin($shipment, $actor);

        if ($rider->logistics_partner_id !== $shipment->pickup_partner_id) {
            throw ValidationException::withMessages(['rider_id' => 'Choose one of your own riders.']);
        }

        return $this->assign($shipment, $rider, $actor, AssignmentType::Pickup);
    }

    /**
     * Whether this account is the logistics admin of the partner handling the parcel's pickup.
     */
    public static function isPickupAdmin(Shipment $shipment, User $actor): bool
    {
        $partner = $actor->logisticsPartner;

        return $shipment->pickup_partner_id !== null
            && $partner !== null
            && $partner->id === $shipment->pickup_partner_id
            && $actor->hasRole(RoleName::Logistics);
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizePickupAdmin(Shipment $shipment, User $actor): void
    {
        if (! self::isPickupAdmin($shipment, $actor)) {
            $this->auditLogger->log('parcel.pickup_assignment_denied', $shipment, null, ['pickup_partner_id' => $shipment->pickup_partner_id], $actor);

            throw new AuthorizationException('Only the logistics admin of the partner handling this pickup can assign its rider.');
        }
    }

    public function assignDelivery(Shipment $shipment, RiderProfile $rider, User $actor): DeliveryAssignment
    {
        return $this->assign($shipment, $rider, $actor, AssignmentType::Delivery);
    }

    /**
     * Take an assigned-but-not-yet-scanned job back, e.g. the rider cannot make it. The parcel has not moved.
     */
    public function unassign(Shipment $shipment, User $actor, string $reason): Shipment
    {
        // Pickup jobs belong to the pickup partner's logistics admin; delivery jobs to the facility.
        // Checked before the transaction so a refused attempt stays in the activity log.
        $current = $shipment->fresh(['sortingFacility']);

        if (in_array($current->status, [ShipmentStatus::PendingPickup, ShipmentStatus::PickupAssigned], true)) {
            $this->authorizePickupAdmin($current, $actor);
        } elseif (! app(CustodyService::class)->worksAt($actor, $current->sortingFacility)) {
            throw new AuthorizationException('Only the sorting facility can take a delivery rider off this parcel.');
        }

        return DB::transaction(function () use ($shipment, $actor, $reason) {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $back = match ($locked->status) {
                ShipmentStatus::PickupAssigned => ShipmentStatus::PendingPickup,
                ShipmentStatus::DeliveryAssigned => ShipmentStatus::ReceivedAtFacility,
                default => throw ValidationException::withMessages(['rider_id' => 'Only a rider who has not scanned the parcel yet can be taken off it.']),
            };

            $job = $this->openJob($locked);
            $job?->forceFill(['status' => AssignmentStatus::Cancelled])->save();
            $updated = $this->statuses->transition($locked, $back, $actor, "Rider removed: {$reason}");
            $this->auditLogger->log("parcel.{$job?->type->value}_rider_unassigned", $updated, ['rider_profile_id' => $job?->rider_profile_id], ['rider_profile_id' => null, 'reason' => $reason], $actor);
            app(Notifier::class)->riderUnassigned($updated, $job?->rider?->user);

            return $updated;
        });
    }

    /**
     * A parcel that cannot be delivered (refused, failed, cancelled after pickup) goes back to the seller from the facility.
     */
    public function returnToSeller(Shipment $shipment, User $actor, string $reason): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor, $reason) {
            /** @var Shipment $locked */
            $locked = Shipment::query()->lockForUpdate()->with('sellerOrder.shop')->findOrFail($shipment->id);

            if (! in_array($locked->status, [ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility], true)) {
                throw ValidationException::withMessages(['reason' => 'Only parcels inside the facility can be returned to the seller.']);
            }

            $shop = $locked->sellerOrder->shop;
            ParcelCustodyTransfer::query()->create([
                'shipment_id' => $locked->id,
                'stage' => ShipmentStatus::ReturnedToSeller->value,
                'from_custodian_type' => $locked->custodian_type,
                'from_custodian_id' => $locked->custodian_id,
                'to_custodian_type' => $shop->getMorphClass(),
                'to_custodian_id' => $shop->id,
                'scanned_by' => $actor->id,
                'method' => 'handover',
                'note' => $reason,
                'scanned_at' => now(),
            ]);
            $locked->forceFill(['custodian_type' => $shop->getMorphClass(), 'custodian_id' => $shop->id])->save();

            return $this->statuses->transition($locked, ShipmentStatus::ReturnedToSeller, $actor, "Returned to seller: {$reason}");
        });
    }

    /**
     * Active riders the facility can dispatch, covering partners first, then least busy.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function ridersFor(Shipment $shipment, AssignmentType $type): Collection
    {
        $address = $type === AssignmentType::Pickup ? $shipment->pickup_address : $shipment->dropoff_address;
        $covering = $this->coveringPartnerIds($address['city'] ?? '', $address['barangay'] ?? null);

        return RiderProfile::query()
            ->where('status', RiderStatus::Active)
            ->whereHas('logisticsPartner', fn ($partners) => $partners->where('status', PartnerStatus::Active))
            ->with(['user:id,name,phone', 'logisticsPartner:id,name'])
            ->withCount(['assignments as open_jobs' => fn ($query) => $query->whereIn('status', [AssignmentStatus::Assigned, AssignmentStatus::Accepted])])
            ->get()
            ->map(fn (RiderProfile $rider) => [
                'id' => $rider->id,
                'name' => $rider->user?->name,
                'partner' => $rider->logisticsPartner?->name,
                'partner_id' => $rider->logistics_partner_id,
                'covers' => in_array($rider->logistics_partner_id, $covering, true),
                'online' => $rider->availability !== RiderAvailability::Offline,
                'open_jobs' => $rider->open_jobs,
            ])
            ->sortBy([fn ($row) => $row['covers'] ? 0 : 1, fn ($row) => $row['online'] ? 0 : 1, fn ($row) => $row['open_jobs']])
            ->values();
    }

    private function assign(Shipment $shipment, RiderProfile $rider, User $actor, AssignmentType $type): DeliveryAssignment
    {
        $rider->loadMissing(['user', 'logisticsPartner']);

        if ($rider->status !== RiderStatus::Active || $rider->logisticsPartner?->status !== PartnerStatus::Active) {
            throw ValidationException::withMessages(['rider_id' => 'This rider or their logistics partner is not active.']);
        }

        $assignment = DB::transaction(function () use ($shipment, $rider, $actor, $type) {
            /** @var Shipment $locked */
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (! $locked->isHubFlow()) {
                throw ValidationException::withMessages(['rider_id' => 'This parcel is dispatched by its logistics partner, not the facility.']);
            }

            // Re-checked on the locked row: the request may have been rerouted to another partner meanwhile.
            if ($type === AssignmentType::Pickup && $locked->pickup_partner_id !== $rider->logistics_partner_id) {
                throw ValidationException::withMessages(['rider_id' => 'This pickup request now belongs to another logistics partner.']);
            }

            [$from, $assigned] = $type === AssignmentType::Pickup
                ? [[ShipmentStatus::PendingPickup, ShipmentStatus::PickupAssigned], ShipmentStatus::PickupAssigned]
                : [[ShipmentStatus::ReceivedAtFacility, ShipmentStatus::ReturnedToFacility, ShipmentStatus::DeliveryAssigned], ShipmentStatus::DeliveryAssigned];

            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['rider_id' => "A parcel that is {$locked->status->label()} cannot get a {$type->value} rider."]);
            }

            // Reassignment before the rider scanned: cancel the previous job, the parcel never left.
            $previous = $this->openJob($locked);
            if ($previous) {
                if ($previous->rider_profile_id === $rider->id) {
                    throw ValidationException::withMessages(['rider_id' => "{$rider->user->name} already has this job."]);
                }
                $previous->forceFill(['status' => AssignmentStatus::Cancelled])->save();
                app(Notifier::class)->riderUnassigned($locked, $previous->rider?->user);
            }

            $job = $locked->assignments()->create([
                'rider_profile_id' => $rider->id,
                'type' => $type,
                'status' => AssignmentStatus::Assigned,
                'assigned_by' => $actor->id,
            ]);

            $partnerColumn = $type === AssignmentType::Pickup ? 'pickup_partner_id' : 'logistics_partner_id';
            $locked->forceFill([$partnerColumn => $rider->logistics_partner_id])->save();

            $note = ($previous ? 'Reassigned' : 'Assigned')." to {$type->value} rider {$rider->user->name} ({$rider->logisticsPartner->name})";

            if ($locked->status === $assigned) {
                $locked->statusHistories()->create(['from_status' => $assigned->value, 'to_status' => $assigned->value, 'note' => $note, 'user_id' => $actor->id]);
            } else {
                $this->statuses->transition($locked, $assigned, $actor, $note);
            }

            $this->auditLogger->log("parcel.{$type->value}_rider_".($previous ? 'reassigned' : 'assigned'), $locked, ['rider_profile_id' => $previous?->rider_profile_id], ['rider_profile_id' => $rider->id, 'logistics_partner_id' => $rider->logistics_partner_id], $actor);

            return $job;
        });

        DB::afterCommit(fn () => $rider->user->notify(new DeliveryAssigned($assignment->load('shipment'))));

        return $assignment;
    }

    private function openJob(Shipment $shipment): ?DeliveryAssignment
    {
        return $shipment->assignments()->whereIn('status', [AssignmentStatus::Assigned, AssignmentStatus::Accepted])->with('rider.user')->latest('id')->first();
    }

    /**
     * @return list<int>
     */
    private function coveringPartnerIds(string $city, ?string $barangay): array
    {
        if (trim($city) === '') {
            return [];
        }

        return ServiceArea::query()
            ->where('is_active', true)
            ->whereRaw('lower(city) = ?', [mb_strtolower(trim($city))])
            ->where(fn ($query) => $query->whereNull('barangay')->when($barangay, fn ($inner) => $inner->orWhereRaw('lower(barangay) = ?', [mb_strtolower(trim($barangay))])))
            ->pluck('logistics_partner_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
