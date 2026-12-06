<?php

use App\Enums\AssignmentStatus;
use App\Enums\CollectionStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\AuditLog;
use App\Models\ParcelCustodyTransfer;
use App\Models\RiderCollection;
use App\Models\RiderProfile;
use App\Models\Shipment;
use App\Models\SortingFacility;
use App\Models\User;
use App\Services\Logistics\CustodyService;
use App\Services\Logistics\HubDispatchService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);
    $this->facility = SortingFacility::factory()->create();
    $this->staff = User::factory()->hub()->create();
    $this->facility->staff()->attach($this->staff);
    $this->rider = RiderProfile::factory()->create();
    $this->parcel = Shipment::factory()->viaHub($this->facility)->create();

    // Walk the parcel to the delivery rider: pickup, facility, dispatch, scan out.
    $pickup = RiderProfile::factory()->create();
    $dispatch = app(HubDispatchService::class);
    $custody = app(CustodyService::class);
    assignHubPickup($this->parcel, $pickup);
    $custody->scan($this->parcel->qrPayload(), $pickup->user);
    $custody->scan($this->parcel->qrPayload(), $this->staff);
    $dispatch->assignDelivery($this->parcel->fresh(), $this->rider, $this->staff);
    $custody->scan($this->parcel->qrPayload(), $this->rider->user);

    $this->actingAs($this->rider->user)->post('/rider/shift/sign-in');
});

function riderStatus(Shipment $shipment, string $status, ?string $note = null)
{
    return test()->actingAs(test()->rider->user)->post("/rider/deliveries/{$shipment->id}/status", ['status' => $status, 'note' => $note]);
}

test('the delivery rider sees the job, goes out and delivers: COD recorded and custody passes to the customer', function () {
    $parcel = $this->parcel;
    $customer = $parcel->sellerOrder->order->customer;

    $this->actingAs($this->rider->user)->get("/rider/deliveries/{$parcel->id}")->assertInertia(fn ($page) => $page
        ->where('job.flow', 'hub')
        ->where('job.next_steps', ['out_for_delivery'])
        ->where('job.cod_amount', '359.00')
        ->where('job.dropoff_address.barangay', 'Bagong Pag-asa'));
    $this->actingAs($this->rider->user)->get('/rider/deliveries?tab=delivery')->assertInertia(fn ($page) => $page->has('jobs.data', 1));

    // A custody handover is never a button.
    riderStatus($parcel, 'returned_to_facility')->assertSessionHasErrors('status');

    riderStatus($parcel, 'out_for_delivery')->assertSessionHasNoErrors();
    $this->actingAs($this->rider->user)->post("/rider/deliveries/{$parcel->id}/deliver", [
        'photo' => UploadedFile::fake()->image('proof.jpg'),
        'recipient_name' => 'Juan',
        'amount_collected' => '359.00',
    ])->assertSessionHasNoErrors();

    $parcel->refresh();
    $collection = RiderCollection::where('shipment_id', $parcel->id)->first();
    $handover = ParcelCustodyTransfer::where('shipment_id', $parcel->id)->latest('id')->first();

    expect($parcel->status)->toBe(ShipmentStatus::Delivered)
        ->and($parcel->delivered_at)->not->toBeNull()
        ->and($parcel->sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Delivered)
        ->and($collection->amount_collected)->toBe('359.00')
        ->and($collection->rider_profile_id)->toBe($this->rider->id)
        ->and($collection->status)->toBe(CollectionStatus::Collected)
        ->and($handover->stage)->toBe('delivered')
        ->and($handover->method)->toBe('handover')
        ->and($handover->to_custodian_id)->toBe($customer->id)
        ->and($parcel->custodian_id)->toBe($customer->id)
        ->and($parcel->assignments()->where('type', 'delivery')->value('status'))->toBe(AssignmentStatus::Completed);

    // Delivering twice is impossible, so COD cannot be recorded twice.
    $this->actingAs($this->rider->user)->post("/rider/deliveries/{$parcel->id}/deliver", ['photo' => UploadedFile::fake()->image('again.jpg'), 'recipient_name' => 'Juan'])->assertNotFound();
    expect(RiderCollection::count())->toBe(1);
});

test('a short COD payment is recorded as a discrepancy against the order', function () {
    riderStatus($this->parcel, 'out_for_delivery');
    $this->actingAs($this->rider->user)->post("/rider/deliveries/{$this->parcel->id}/deliver", [
        'photo' => UploadedFile::fake()->image('proof.jpg'), 'recipient_name' => 'Juan', 'amount_collected' => '300.00',
    ])->assertSessionHasNoErrors();

    $collection = RiderCollection::first();
    expect($collection->status)->toBe(CollectionStatus::Discrepancy)
        ->and($collection->amount_due)->toBe('359.00')
        ->and($collection->amount_collected)->toBe('300.00');
});

test('failed attempts: retry after a missed attempt, refused parcels go back to the facility and can be redelivered', function () {
    $parcel = $this->parcel;
    riderStatus($parcel, 'out_for_delivery');

    riderStatus($parcel, 'delivery_attempted')->assertSessionHasErrors('note');
    riderStatus($parcel, 'delivery_attempted', 'Gate locked')->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::DeliveryAttempted)->and($parcel->fresh()->attempts)->toBe(1);

    riderStatus($parcel, 'out_for_delivery')->assertSessionHasNoErrors();
    riderStatus($parcel, 'refused', 'Customer refused the parcel')->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::Refused)
        ->and(RiderCollection::count())->toBe(0);

    // A refused parcel cannot go out again; it is scanned back in at the facility.
    riderStatus($parcel, 'out_for_delivery')->assertSessionHasErrors('status');
    $this->actingAs($this->staff)->post('/hub/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();

    $parcel->refresh();
    expect($parcel->status)->toBe(ShipmentStatus::ReturnedToFacility)
        ->and($parcel->custodian_id)->toBe($this->facility->id)
        ->and($parcel->assignments()->where('rider_profile_id', $this->rider->id)->value('status'))->toBe(AssignmentStatus::Completed);

    // Redelivery with another rider.
    $second = RiderProfile::factory()->create();
    $this->actingAs($this->staff)->post("/hub/parcels/{$parcel->id}/delivery-rider", ['rider_id' => $second->id])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::DeliveryAssigned);
});

test('the facility returns an undeliverable parcel to the seller and stock comes back', function () {
    $parcel = $this->parcel;
    $variation = $parcel->sellerOrder->items()->first()->variation;
    $stockBefore = $variation->fresh()->stock;
    riderStatus($parcel, 'out_for_delivery');
    riderStatus($parcel, 'failed_delivery', 'Address does not exist');
    $this->actingAs($this->staff)->post('/hub/scan', ['code' => $parcel->qrPayload()]);

    $this->actingAs($this->staff)->post("/hub/parcels/{$parcel->id}/return-to-seller", ['reason' => 'Undeliverable'])->assertSessionHasNoErrors();

    $parcel->refresh();
    expect($parcel->status)->toBe(ShipmentStatus::ReturnedToSeller)
        ->and($parcel->custodian_id)->toBe($parcel->sellerOrder->shop_id)
        ->and($parcel->sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Returned)
        ->and($variation->fresh()->stock)->toBe($stockBefore + 2)
        ->and(ParcelCustodyTransfer::where('shipment_id', $parcel->id)->latest('id')->value('stage'))->toBe('returned_to_seller')
        ->and(RiderCollection::count())->toBe(0);
});

test('a pickup rider cannot drop a hub pickup: it stays assigned until the logistics admin reassigns it', function () {
    $fresh = Shipment::factory()->viaHub($this->facility)->create();
    $rider = RiderProfile::factory()->create();
    assignHubPickup($fresh, $rider);
    $this->actingAs($rider->user)->post('/rider/shift/sign-in');

    $this->actingAs($rider->user)->post("/rider/deliveries/{$fresh->id}/status", ['status' => 'declined', 'note' => 'Motorcycle broke down'])->assertSessionHasNoErrors();
    expect($fresh->fresh()->status)->toBe(ShipmentStatus::PickupAssigned)
        ->and($fresh->assignments()->value('status'))->toBe(AssignmentStatus::Assigned)
        ->and(DatabaseNotification::where('notifiable_id', $rider->logisticsPartner->user_id)->where('data->type', 'pickup.rider_unavailable')->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'parcel.pickup_rider_unavailable')->exists())->toBeTrue();

    // The delivery rider already scanned theirs.
    riderStatus($this->parcel, 'declined', 'Changed my mind')->assertSessionHasErrors('status');
});
