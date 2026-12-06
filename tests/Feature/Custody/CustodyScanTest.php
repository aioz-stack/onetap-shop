<?php

use App\Enums\AssignmentStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\AuditLog;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Models\SortingFacility;
use App\Models\User;
use App\Services\Logistics\HubDispatchService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);
    $this->facility = SortingFacility::factory()->create();
    $this->staff = User::factory()->hub()->create();
    $this->facility->staff()->attach($this->staff);
    $this->pickupRider = RiderProfile::factory()->create();
    $this->deliveryRider = RiderProfile::factory()->create();
    $this->parcel = Shipment::factory()->viaHub($this->facility)->create(['pickup_partner_id' => $this->pickupRider->logistics_partner_id]);
    $this->pickupAdmin = $this->pickupRider->logisticsPartner->owner;
});

/** The pickup partner's logistics admin assigns (or reassigns) the pickup rider. */
function assignPickupAs(User $admin, Shipment $parcel, RiderProfile $rider)
{
    return test()->actingAs($admin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $rider->id]);
}

function scanAs(User $user, Shipment $shipment, ?string $code = null, string $panel = 'rider')
{
    return test()->actingAs($user)->post("/{$panel}/scan", ['code' => $code ?? $shipment->qrPayload(), 'method' => 'scan', 'lat' => 17.61, 'lng' => 121.72]);
}

test('a parcel moves seller → pickup rider → facility → delivery rider, one recorded scan per handover', function () {
    $parcel = $this->parcel;
    $shop = $parcel->sellerOrder->shop;

    // The logistics admin assigns a pickup rider; nothing moves until the rider scans.
    assignPickupAs($this->pickupAdmin, $parcel, $this->pickupRider)->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned)
        ->and($parcel->fresh()->pickup_partner_id)->toBe($this->pickupRider->logistics_partner_id)
        ->and($parcel->fresh()->custodian_id)->toBe($shop->id);

    // Pickup rider scans at the shop: preview, then confirm.
    $this->actingAs($this->pickupRider->user)->postJson('/rider/scan/preview', ['code' => $parcel->qrPayload()])
        ->assertOk()
        ->assertJsonPath('action.stage', 'picked_up')
        ->assertJsonPath('action.to', 'Rider · '.$this->pickupRider->user->name);
    scanAs($this->pickupRider->user, $parcel)->assertSessionHasNoErrors();

    $parcel->refresh();
    expect($parcel->status)->toBe(ShipmentStatus::PickedUp)
        ->and($parcel->custodian)->toBeInstanceOf(RiderProfile::class)
        ->and($parcel->custodian_id)->toBe($this->pickupRider->id)
        ->and($parcel->picked_up_at)->not->toBeNull()
        ->and($parcel->sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Shipping);

    // Facility scans it in; the pickup rider's job is finished.
    scanAs($this->staff, $parcel, panel: 'hub')->assertSessionHasNoErrors();
    $parcel->refresh();
    expect($parcel->status)->toBe(ShipmentStatus::ReceivedAtFacility)
        ->and($parcel->custodian)->toBeInstanceOf(SortingFacility::class)
        ->and($parcel->received_at_facility_at)->not->toBeNull()
        ->and($parcel->assignments()->where('type', 'pickup')->value('status'))->toBe(AssignmentStatus::Completed);

    // Sorted and assigned to a delivery rider of another partner, who scans it out.
    $this->actingAs($this->staff)->post("/hub/parcels/{$parcel->id}/delivery-rider", ['rider_id' => $this->deliveryRider->id])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::DeliveryAssigned)
        ->and($parcel->fresh()->logistics_partner_id)->toBe($this->deliveryRider->logistics_partner_id);

    scanAs($this->deliveryRider->user, $parcel)->assertSessionHasNoErrors();
    $parcel->refresh();
    expect($parcel->status)->toBe(ShipmentStatus::WithDeliveryRider)
        ->and($parcel->custodian_id)->toBe($this->deliveryRider->id)
        ->and($parcel->assignments()->where('type', 'delivery')->value('status'))->toBe(AssignmentStatus::Accepted);

    $transfers = ParcelCustodyTransfer::where('shipment_id', $parcel->id)->orderBy('id')->get();
    expect($transfers->pluck('stage')->all())->toBe(['picked_up', 'received_at_facility', 'with_delivery_rider'])
        ->and($transfers[0]->from_custodian_id)->toBe($shop->id)
        ->and($transfers[0]->scanned_by)->toBe($this->pickupRider->user_id)
        ->and($transfers[0]->lat)->toBe('17.6100000')
        ->and($transfers[1]->from_custodian_id)->toBe($this->pickupRider->id)
        ->and($transfers[1]->to_custodian_id)->toBe($this->facility->id)
        ->and($transfers[2]->to_custodian_id)->toBe($this->deliveryRider->id)
        ->and($transfers->every(fn ($transfer) => $transfer->scanned_at !== null))->toBeTrue()
        ->and(AuditLog::where('action', 'parcel.custody_transferred')->count())->toBe(3);
});

test('invalid, forged and direct-flow codes are rejected', function () {
    assignPickupAs($this->pickupAdmin, $this->parcel, $this->pickupRider);
    $rider = $this->pickupRider->user;

    scanAs($rider, $this->parcel, 'https://example.com/not-a-waybill')->assertSessionHasErrors(['code' => 'This is not an Onetap waybill QR code.']);
    scanAs($rider, $this->parcel, "ONETAP-WB:{$this->parcel->tracking_number}:forgedtoken")->assertSessionHasErrors('code');
    scanAs($rider, $this->parcel, 'ONETAP-WB:OTXNOPE:x')->assertSessionHasErrors('code');

    $direct = Shipment::factory()->create();
    scanAs($rider, $direct)->assertSessionHasErrors('code');

    expect(ParcelCustodyTransfer::count())->toBe(0)->and($this->parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned);
});

test('only the assigned rider can collect, repeated scans are refused, and stages cannot be skipped', function () {
    $parcel = $this->parcel;

    // Nobody can scan before a pickup rider is assigned.
    scanAs($this->pickupRider->user, $parcel)->assertSessionHasErrors('code');

    assignPickupAs($this->pickupAdmin, $parcel, $this->pickupRider);

    // Another rider, and the facility (skipping the pickup), are refused.
    scanAs($this->deliveryRider->user, $parcel)->assertSessionHasErrors('code');
    scanAs($this->staff, $parcel, panel: 'hub')->assertSessionHasErrors('code');

    scanAs($this->pickupRider->user, $parcel)->assertSessionHasNoErrors();
    scanAs($this->pickupRider->user, $parcel)->assertSessionHasErrors(['code' => "{$parcel->tracking_number} is already in your custody (Picked Up by Rider)."]);

    // Staff of another facility cannot receive it.
    $stranger = User::factory()->hub()->create();
    SortingFacility::factory()->create()->staff()->attach($stranger);
    $this->actingAs($stranger)->postJson('/hub/scan/preview', ['code' => $parcel->qrPayload()])->assertUnprocessable();

    scanAs($this->staff, $parcel, panel: 'hub')->assertSessionHasNoErrors();
    scanAs($this->staff, $parcel, panel: 'hub')->assertSessionHasErrors('code');

    // The delivery rider cannot take it out before being assigned.
    scanAs($this->deliveryRider->user, $parcel)->assertSessionHasErrors('code');

    expect(ParcelCustodyTransfer::count())->toBe(2)
        ->and($parcel->fresh()->custodian_id)->toBe($this->facility->id);
});

test('reassigning a rider before the scan hands the job to the new rider only', function () {
    $parcel = $this->parcel;
    $other = RiderProfile::factory()->create(['logistics_partner_id' => $this->pickupRider->logistics_partner_id]);

    assignPickupAs($this->pickupAdmin, $parcel, $this->pickupRider);
    assignPickupAs($this->pickupAdmin, $parcel, $other)->assertSessionHasNoErrors();

    expect($parcel->assignments()->where('rider_profile_id', $this->pickupRider->id)->value('status'))->toBe(AssignmentStatus::Cancelled)
        ->and($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned);

    scanAs($this->pickupRider->user, $parcel)->assertSessionHasErrors('code');
    scanAs($other->user, $parcel)->assertSessionHasNoErrors();

    // Once scanned, the pickup is no longer the logistics admin's to change.
    $this->actingAs($this->pickupAdmin)->post("/logistics/shipments/{$parcel->id}/unassign", ['reason' => 'Too late'])->assertForbidden();
    assignPickupAs($this->pickupAdmin, $parcel, $this->pickupRider)->assertForbidden();
});

test('unassigning before pickup puts the parcel back in the queue', function () {
    assignPickupAs($this->pickupAdmin, $this->parcel, $this->pickupRider);
    $this->actingAs($this->pickupAdmin)->post("/logistics/shipments/{$this->parcel->id}/unassign", ['reason' => 'Rider sick'])->assertSessionHasNoErrors();

    expect($this->parcel->fresh()->status)->toBe(ShipmentStatus::PendingPickup)
        ->and($this->parcel->assignments()->value('status'))->toBe(AssignmentStatus::Cancelled);
});

test('hub staff cannot assign or remove pickup riders, and cannot dispatch parcels of another facility', function () {
    $this->actingAs($this->staff)->post("/hub/parcels/{$this->parcel->id}/pickup-rider", ['rider_id' => $this->pickupRider->id])->assertMethodNotAllowed();
    expect(fn () => app(HubDispatchService::class)->assignPickup($this->parcel, $this->pickupRider, $this->staff))
        ->toThrow(AuthorizationException::class);

    assignPickupAs($this->pickupAdmin, $this->parcel, $this->pickupRider);
    $this->actingAs($this->staff)->post("/hub/parcels/{$this->parcel->id}/unassign", ['reason' => 'x'])->assertForbidden();
    expect($this->parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned);

    $foreign = Shipment::factory()->viaHub()->create();
    $this->actingAs($this->staff)->post("/hub/parcels/{$foreign->id}/delivery-rider", ['rider_id' => $this->deliveryRider->id])->assertNotFound();
});
