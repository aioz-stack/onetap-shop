<?php

use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\Shop;
use App\Models\SortingFacility;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);
});

function hubStaff(SortingFacility $facility): User
{
    $user = User::factory()->hub()->create();
    $facility->staff()->attach($user);

    return $user;
}

test('with a sorting facility, a packed order becomes a hub parcel with a unique QR waybill held by the shop', function () {
    $facility = SortingFacility::factory()->create();
    $order = SellerOrder::factory()->status(SellerOrderStatus::Processing)->create();
    $seller = $order->shop->sellerProfile->user;

    $this->actingAs($seller)->post("/seller/orders/{$order->id}/ready")->assertSessionHasNoErrors();

    $shipment = $order->fresh()->shipment;
    expect($shipment->flow)->toBe(ShipmentStatus::FLOW_HUB)
        ->and($shipment->sorting_facility_id)->toBe($facility->id)
        ->and($shipment->logistics_partner_id)->toBeNull()
        ->and($shipment->status)->toBe(ShipmentStatus::PendingPickup)
        ->and(strlen($shipment->waybill_token))->toBe(40)
        ->and($shipment->qrPayload())->toBe("ONETAP-WB:{$shipment->tracking_number}:{$shipment->waybill_token}")
        ->and($shipment->custodian)->toBeInstanceOf(Shop::class)
        ->and($shipment->custodian_id)->toBe($order->shop_id)
        ->and($shipment->toArray())->not->toHaveKey('waybill_token');

    $this->actingAs($seller)->get("/seller/orders/{$order->id}/waybill")->assertInertia(fn (Assert $page) => $page
        ->component('Shared/Waybill')
        ->where('waybill.qr', $shipment->qrPayload())
        ->where('waybill.cod_amount', '359.00')
        ->where('waybill.facility.code', $facility->code)
        ->has('waybill.items', 1));

    // Another seller cannot open it.
    $this->actingAs(Shop::factory()->create()->sellerProfile->user)->get("/seller/orders/{$order->id}/waybill")->assertNotFound();
});

test('without a sorting facility, parcels keep the direct partner flow', function () {
    $order = SellerOrder::factory()->status(SellerOrderStatus::Processing)->create();

    $this->actingAs($order->shop->sellerProfile->user)->post("/seller/orders/{$order->id}/ready")->assertSessionHasNoErrors();

    expect($order->fresh()->shipment->flow)->toBe(ShipmentStatus::FLOW_DIRECT)
        ->and($order->fresh()->shipment->sorting_facility_id)->toBeNull();
});

test('hub staff see only their facility parcels, filtered by stage and destination', function () {
    $facility = SortingFacility::factory()->create();
    $staff = hubStaff($facility);
    $mine = Shipment::factory()->viaHub($facility)->status(ShipmentStatus::ReceivedAtFacility)->create(['dropoff_address' => ['barangay' => 'Carig Sur', 'recipient_name' => 'Ana']]);
    Shipment::factory()->viaHub($facility)->status(ShipmentStatus::ReceivedAtFacility)->create(['dropoff_address' => ['barangay' => 'Ugac Norte']]);
    $other = Shipment::factory()->viaHub()->status(ShipmentStatus::ReceivedAtFacility)->create();

    $this->actingAs($staff)->get('/hub')->assertInertia(fn (Assert $page) => $page->component('Hub/Dashboard')->where('counts.in_facility', 2)->has('byBarangay', 2));

    $this->actingAs($staff)->get('/hub/parcels?tab=in_facility&barangay=Carig+Sur')->assertInertia(fn (Assert $page) => $page
        ->has('parcels.data', 1)
        ->where('parcels.data.0.id', $mine->id)
        ->where('parcels.data.0.status_label', 'Received at Sorting Facility'));

    $this->actingAs($staff)->get("/hub/parcels/{$mine->id}")->assertOk();
    $this->actingAs($staff)->get("/hub/parcels/{$mine->id}/waybill")->assertInertia(fn (Assert $page) => $page->where('waybill.qr', $mine->qrPayload()));
    $this->actingAs($staff)->get("/hub/parcels/{$other->id}")->assertNotFound();
});

test('hub staff without a facility, and other roles, cannot open the hub panel', function () {
    $this->actingAs(User::factory()->hub()->create())->get('/hub')->assertForbidden();
    $this->actingAs(User::factory()->rider()->create())->get('/hub')->assertForbidden();

    SortingFacility::factory()->create();
    $this->actingAs(User::factory()->admin()->create())->get('/hub')->assertOk();
});
