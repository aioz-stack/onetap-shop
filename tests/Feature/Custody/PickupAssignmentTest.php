<?php

use App\Enums\AssignmentStatus;
use App\Enums\RiderStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\AuditLog;
use App\Models\LogisticsPartner;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderProfile;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\SortingFacility;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
| Pickup requests on the sorting-facility flow: only the logistics admin of the partner the request
| is routed to may assign, reassign or remove the pickup rider; only that rider may confirm the
| pickup by scanning the waybill; every attempt is in the activity log. Checked on the server.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);
    $this->admin = User::factory()->admin()->create();
    $this->facility = SortingFacility::factory()->create();

    $this->partner = LogisticsPartner::factory()->create(['name' => 'Ugac Couriers']);
    $this->partner->serviceAreas()->create(['region' => 'Region II (Cagayan Valley)', 'province' => 'Cagayan Valley', 'city' => 'Tuguegarao City', 'barangay' => 'Ugac Norte', 'delivery_fee' => 80]);
    $this->logisticsAdmin = $this->partner->owner;
    $this->rider = RiderProfile::factory()->create(['logistics_partner_id' => $this->partner->id]);
    $this->otherRider = RiderProfile::factory()->create(['logistics_partner_id' => $this->partner->id]);

    $this->otherPartner = LogisticsPartner::factory()->create();
    $this->foreignRider = RiderProfile::factory()->create(['logistics_partner_id' => $this->otherPartner->id]);

    $this->order = SellerOrder::factory()->status(SellerOrderStatus::Processing)->create();
    $this->order->shop->update(['name' => 'Santos Bakery', 'pickup_street' => '12 Mabini St.', 'pickup_barangay' => 'Ugac Norte', 'pickup_city' => 'Tuguegarao City', 'pickup_province' => 'Cagayan Valley', 'pickup_phone' => '09171112222']);
    $this->seller = $this->order->shop->sellerProfile->user;
});

function readyForPickup(): Shipment
{
    test()->actingAs(test()->seller)->post('/seller/orders/'.test()->order->id.'/ready')->assertSessionHasNoErrors();

    return test()->order->fresh()->shipment;
}

test('marking Ready for Pickup creates a pending pickup request for the covering partner, which no rider can see or claim', function () {
    $parcel = readyForPickup();

    expect($parcel->status)->toBe(ShipmentStatus::PendingPickup)
        ->and($parcel->pickup_partner_id)->toBe($this->partner->id)
        ->and($parcel->assignments()->count())->toBe(0)
        ->and(AuditLog::where('action', 'parcel.pickup_requested')->where('auditable_id', $parcel->id)->exists())->toBeTrue()
        ->and(DatabaseNotification::where('notifiable_id', $this->logisticsAdmin->id)->where('data->type', 'pickup.requested')->exists())->toBeTrue();

    // On the logistics admin's pickup monitoring, waiting for a rider.
    $this->actingAs($this->logisticsAdmin)->get('/logistics')->assertInertia(fn (Assert $page) => $page
        ->where('waiting.0.id', $parcel->id)
        ->where('waiting.0.rider', null));
    $this->actingAs($this->logisticsAdmin)->get('/logistics/shipments?tab=incoming')->assertInertia(fn (Assert $page) => $page
        ->where('shipments.data.0.id', $parcel->id)
        ->where('shipments.data.0.can_assign', true));

    // Riders cannot see, open or scan an unassigned request.
    $this->actingAs($this->rider->user)->get('/rider/deliveries')->assertInertia(fn (Assert $page) => $page->where('jobs.data', []));
    $this->actingAs($this->rider->user)->get("/rider/deliveries/{$parcel->id}")->assertNotFound();
    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasErrors('code');
    Sanctum::actingAs($this->rider->user);
    $this->getJson('/api/v1/rider/assignments')->assertOk()->assertJsonCount(0, 'data');

    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PendingPickup)
        ->and(ParcelCustodyTransfer::count())->toBe(0)
        ->and(AuditLog::where('action', 'parcel.scan_rejected')->value('new_values'))->toMatchArray(['tracking_number' => $parcel->tracking_number, 'step' => 'confirm', 'rider_profile_id' => $this->rider->id]);
});

test('a request no partner covers stays pending until an administrator routes it to a partner', function () {
    $this->order->shop->update(['pickup_barangay' => 'Centro 1']);
    $parcel = readyForPickup();

    expect($parcel->pickup_partner_id)->toBeNull()
        ->and(DatabaseNotification::where('notifiable_id', $this->admin->id)->where('data->type', 'shipment.unrouted')->exists())->toBeTrue();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id])->assertNotFound();

    $this->actingAs($this->admin)->post("/admin/logistics/shipments/{$parcel->id}/route", ['partner_id' => $this->partner->id])->assertSessionHasNoErrors();
    expect($parcel->fresh()->pickup_partner_id)->toBe($this->partner->id)->and($parcel->fresh()->logistics_partner_id)->toBeNull();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id])->assertSessionHasNoErrors();
});

test('only the logistics admin can assign, and only an active rider of their own partner', function () {
    $parcel = readyForPickup();

    // Another partner, the sorting facility, the marketplace admin and riders are all refused by the server.
    $this->actingAs($this->otherPartner->owner)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->foreignRider->id])->assertNotFound();
    $hubStaff = User::factory()->hub()->create();
    $this->facility->staff()->attach($hubStaff);
    $this->actingAs($hubStaff)->post("/hub/parcels/{$parcel->id}/pickup-rider", ['rider_id' => $this->rider->id])->assertMethodNotAllowed();
    $this->actingAs($this->admin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id])->assertForbidden();
    $this->actingAs($this->rider->user)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id])->assertForbidden();

    // Only active riders of this partner are selectable.
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->foreignRider->id])->assertSessionHasErrors('rider_id');
    $this->otherRider->update(['status' => RiderStatus::Suspended]);
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->otherRider->id])->assertSessionHasErrors('rider_id');
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PendingPickup);

    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned)
        ->and(AuditLog::where('action', 'parcel.pickup_rider_assigned')->where('user_id', $this->logisticsAdmin->id)->value('new_values'))->toMatchArray(['rider_profile_id' => $this->rider->id]);
});

test('the assigned rider is notified with order, tracking, seller contact, full pickup address, parcel and instructions', function () {
    $parcel = readyForPickup();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id]);

    $alert = DatabaseNotification::where('notifiable_id', $this->rider->user_id)->latest('id')->firstOrFail()->data;
    $item = $this->order->items()->first();

    expect($alert['title'])->toBe('New pickup assigned')
        ->and($alert['order_reference'])->toBe($this->order->reference)
        ->and($alert['tracking_number'])->toBe($parcel->tracking_number)
        ->and($alert['seller'])->toBe(['name' => 'Santos Bakery', 'phone' => '09171112222'])
        ->and($alert['pickup_address'])->toBe('12 Mabini St., Ugac Norte, Tuguegarao City, Cagayan Valley')
        ->and($alert['parcel']['items'][0])->toContain("{$item->quantity}× {$item->product_name}")
        ->and($alert['instructions'])->toContain('scan the waybill QR code')
        ->and($alert['body'])->toContain($parcel->tracking_number)->toContain('09171112222');
});

test('a rider who cannot make it cannot drop the pickup; only the logistics admin reassigns it', function () {
    $parcel = readyForPickup();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id]);
    $this->actingAs($this->rider->user)->post('/rider/shift/sign-in');

    $this->actingAs($this->rider->user)->get("/rider/deliveries/{$parcel->id}")->assertInertia(fn (Assert $page) => $page->where('job.decline_mode', 'report'));
    $this->actingAs($this->rider->user)->post("/rider/deliveries/{$parcel->id}/status", ['status' => 'declined', 'note' => 'Flat tyre'])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned)
        ->and($parcel->assignments()->sole()->status)->toBe(AssignmentStatus::Assigned)
        ->and(DatabaseNotification::where('notifiable_id', $this->logisticsAdmin->id)->where('data->type', 'pickup.rider_unavailable')->exists())->toBeTrue();

    // Another rider cannot take it over by scanning; the logistics admin reassigns.
    $this->actingAs($this->otherRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasErrors('code');
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->otherRider->id])->assertSessionHasNoErrors();

    expect($parcel->assignments()->where('rider_profile_id', $this->rider->id)->value('status'))->toBe(AssignmentStatus::Cancelled)
        ->and(AuditLog::where('action', 'parcel.pickup_rider_reassigned')->value('old_values'))->toBe(['rider_profile_id' => $this->rider->id])
        ->and(DatabaseNotification::where('notifiable_id', $this->rider->user_id)->where('data->type', 'job.removed')->exists())->toBeTrue();

    // The first rider's assignment is no longer valid.
    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasErrors('code');
    $this->actingAs($this->otherRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
});

test('pickup confirmation by QR records rider, date and time once; duplicates and unauthorized scans are refused and logged', function () {
    $parcel = readyForPickup();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id]);

    // Wrong rider, foreign rider: refused before anything moves.
    $this->actingAs($this->otherRider->user)->postJson('/rider/scan/preview', ['code' => $parcel->qrPayload()])->assertUnprocessable();
    $this->actingAs($this->foreignRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasErrors('code');

    $this->travelTo(now()->setTime(9, 30));
    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $parcel->qrPayload(), 'method' => 'scan'])->assertSessionHasNoErrors();
    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasErrors(['code' => "{$parcel->tracking_number} is already in your custody (Picked Up by Rider)."]);

    $parcel->refresh();
    $confirmation = AuditLog::where('action', 'parcel.pickup_confirmed')->sole();
    expect($parcel->status)->toBe(ShipmentStatus::PickedUp)
        ->and($parcel->picked_up_at->format('H:i'))->toBe('09:30')
        ->and(ParcelCustodyTransfer::where('stage', 'picked_up')->sole()->scanned_by)->toBe($this->rider->user_id)
        ->and($confirmation->user_id)->toBe($this->rider->user_id)
        ->and($confirmation->new_values)->toMatchArray(['rider_profile_id' => $this->rider->id, 'picked_up_at' => $parcel->picked_up_at->toIso8601String()])
        ->and(AuditLog::where('action', 'parcel.scan_rejected')->count())->toBe(3)
        // The waybill's secret token never reaches the activity log.
        ->and(AuditLog::query()->get()->contains(fn ($log) => str_contains(json_encode([$log->old_values, $log->new_values]), $parcel->waybill_token)))->toBeFalse();

    // Picked up: the logistics admin can no longer change the rider.
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->otherRider->id])->assertForbidden();
});

test('a rider whose account was suspended after assignment cannot confirm the pickup', function () {
    $parcel = readyForPickup();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id]);
    $this->rider->update(['status' => RiderStatus::Suspended]);

    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasErrors('code');
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned);
});

test('the logistics API applies the same assignment rules', function () {
    $parcel = readyForPickup();

    Sanctum::actingAs($this->otherPartner->owner);
    $this->postJson("/api/v1/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->foreignRider->id])->assertNotFound();

    Sanctum::actingAs($this->logisticsAdmin);
    $this->postJson("/api/v1/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->foreignRider->id])->assertUnprocessable();
    $this->postJson("/api/v1/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id])->assertOk();
    $this->postJson("/api/v1/logistics/shipments/{$parcel->id}/unassign", ['reason' => 'Rider sick'])->assertOk();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PendingPickup)
        ->and(AuditLog::where('action', 'parcel.pickup_rider_unassigned')->exists())->toBeTrue();
});

test('camera scans and uploaded QR images go through exactly the same checks and pickup confirmation', function (string $method) {
    $parcel = readyForPickup();
    $code = $parcel->qrPayload();

    // Before assignment, and for a rider who is not assigned, the captured code is refused either way.
    $this->actingAs($this->rider->user)->postJson('/rider/scan/preview', ['code' => $code, 'method' => $method])->assertUnprocessable()
        ->assertJsonPath('errors.code.0', "{$parcel->tracking_number} is Pending Pickup. No pickup rider has been assigned yet. Only the logistics admin can assign one.");
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id]);
    $this->actingAs($this->otherRider->user)->post('/rider/scan', ['code' => $code, 'method' => $method])->assertSessionHasErrors('code');
    $this->actingAs($this->rider->user)->postJson('/rider/scan/preview', ['code' => "ONETAP-WB:{$parcel->tracking_number}:forged", 'method' => $method])->assertUnprocessable();

    // Verified: order, tracking, seller and pickup address, parcel contents, before anything is recorded.
    $item = $this->order->items()->first();
    $this->actingAs($this->rider->user)->postJson('/rider/scan/preview', ['code' => $code, 'method' => $method])->assertOk()
        ->assertJsonPath('method', $method)
        ->assertJsonPath('action.stage', 'picked_up')
        ->assertJsonPath('parcel.reference', $this->order->reference)
        ->assertJsonPath('parcel.tracking_number', $parcel->tracking_number)
        ->assertJsonPath('parcel.seller', ['name' => 'Santos Bakery', 'phone' => '09171112222'])
        ->assertJsonPath('parcel.pickup_address', '12 Mabini St., Ugac Norte, Tuguegarao City, Cagayan Valley')
        ->assertJsonPath('parcel.items.0.quantity', $item->quantity);
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned);

    // Confirm Parcel Pickup: picked up, rider and exact time recorded, with how the code was captured.
    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $code, 'method' => $method])->assertSessionHasNoErrors();
    $transfer = ParcelCustodyTransfer::where('stage', 'picked_up')->sole();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickedUp)
        ->and($transfer->method)->toBe($method)
        ->and($transfer->to_custodian_id)->toBe($this->rider->id)
        ->and($transfer->scanned_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'parcel.pickup_confirmed')->sole()->new_values)->toMatchArray(['rider_profile_id' => $this->rider->id, 'method' => $method]);

    // Repeating it, by either method, is refused: no second transaction.
    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $code, 'method' => $method === 'scan' ? 'upload' : 'scan'])->assertSessionHasErrors('code');
    expect(ParcelCustodyTransfer::count())->toBe(1)
        ->and(AuditLog::where('action', 'parcel.scan_rejected')->where('new_values->method', $method)->count())->toBeGreaterThanOrEqual(3);

    // The logistics admin's pickup monitoring moves it from waiting to picked up.
    $this->actingAs($this->logisticsAdmin)->get('/logistics')->assertInertia(fn (Assert $page) => $page
        ->where('waiting', [])
        ->where('recentPickups.0.shipment_id', $parcel->id)
        ->where('recentPickups.0.rider_id', $this->rider->id)
        ->where('recentPickups.0.method', $method));
})->with(['camera scan' => 'scan', 'uploaded image' => 'upload']);

test('unknown capture methods are rejected and waybills of cancelled orders are no longer valid', function () {
    $parcel = readyForPickup();
    $this->actingAs($this->logisticsAdmin)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->rider->id]);

    $this->actingAs($this->rider->user)->post('/rider/scan', ['code' => $parcel->qrPayload(), 'method' => 'screenshot-bypass'])->assertSessionHasErrors('method');

    $this->order->forceFill(['status' => SellerOrderStatus::Cancelled])->save();
    $this->actingAs($this->rider->user)->postJson('/rider/scan/preview', ['code' => $parcel->qrPayload(), 'method' => 'upload'])->assertUnprocessable()
        ->assertJsonPath('errors.code.0', "This waybill is no longer valid: order {$this->order->reference} was Cancelled.");
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickupAssigned)->and(ParcelCustodyTransfer::count())->toBe(0);
});
