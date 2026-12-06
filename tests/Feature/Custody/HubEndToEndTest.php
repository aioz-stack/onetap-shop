<?php

use App\Enums\CollectionStatus;
use App\Enums\RemittanceStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\TransactionType;
use App\Models\LogisticsPartner;
use App\Models\ParcelCustodyTransfer;
use App\Models\PartnerRemittance;
use App\Models\Product;
use App\Models\RiderProfile;
use App\Models\RiderRemittance;
use App\Models\SellerOrder;
use App\Models\Shop;
use App\Models\SortingFacility;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/*
| The complete sorting-facility workflow with real HTTP requests and database records, using the
| example from the specification: ₱1,000 of products + ₱100 rider fee = ₱1,100 COD;
| admin fee 5.61% = ₱56.10; seller net ₱943.90.
*/

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);

    $this->admin = User::factory()->admin()->create();
    $this->facility = SortingFacility::factory()->create();
    $this->hubStaff = User::factory()->hub()->create();
    $this->facility->staff()->attach($this->hubStaff);

    // Two partners: one collects from sellers, the other delivers in the customer's barangay.
    $this->pickupPartner = LogisticsPartner::factory()->create();
    $this->deliveryPartner = LogisticsPartner::factory()->create(['base_delivery_fee' => '100.00']);
    $this->deliveryPartner->serviceAreas()->create(['region' => 'Region II (Cagayan Valley)', 'province' => 'Cagayan Valley', 'city' => 'Tuguegarao City', 'barangay' => 'Carig Sur', 'delivery_fee' => 100]);
    // The pickup partner covers the seller's barangay, so pickup requests from this shop are routed to it.
    $this->pickupPartner->serviceAreas()->create(['region' => 'Region II (Cagayan Valley)', 'province' => 'Cagayan Valley', 'city' => 'Tuguegarao City', 'barangay' => 'Ugac Norte', 'delivery_fee' => 90]);
    $this->pickupRider = RiderProfile::factory()->create(['logistics_partner_id' => $this->pickupPartner->id]);
    $this->deliveryRider = RiderProfile::factory()->create(['logistics_partner_id' => $this->deliveryPartner->id]);

    $this->shop = Shop::factory()->create(['pickup_barangay' => 'Ugac Norte', 'pickup_city' => 'Tuguegarao City', 'pickup_province' => 'Cagayan Valley', 'pickup_region' => 'Region II (Cagayan Valley)']);
    $this->seller = $this->shop->sellerProfile->user;
    $product = Product::factory()->create(['shop_id' => $this->shop->id, 'base_price' => '250.00']);
    $this->variation = $product->variations()->first();
    $this->variation->update(['price' => '250.00', 'stock' => 10, 'reserved' => 0]);

    $this->customer = User::factory()->customer()->create();
    $this->address = $this->customer->addresses()->create(['recipient_name' => 'Ana Cruz', 'phone' => '09171234567', 'region' => 'Region II (Cagayan Valley)', 'province' => 'Cagayan Valley', 'city' => 'Tuguegarao City', 'barangay' => 'Carig Sur', 'street' => '7 Rizal St.', 'is_default' => true]);
});

test('checkout → seller → pickup scan → facility scan → delivery scan → COD → rider and partner remittances → admin settlement', function () {
    // 1. Customer checks out: ₱1,000 of products + ₱100 rider fee, cash on delivery.
    $this->actingAs($this->customer)->post('/cart/items', ['variation_id' => $this->variation->id, 'quantity' => 4])->assertSessionHasNoErrors();
    $this->actingAs($this->customer)->post('/checkout', ['address_id' => $this->address->id, 'payment_method' => 'cod', 'notes' => 'Call on arrival'])->assertSessionHasNoErrors();
    $order = SellerOrder::query()->sole();
    expect($order->items_subtotal)->toBe('1000.00')
        ->and($order->shipping_fee)->toBe('100.00')
        ->and($order->total)->toBe('1100.00')
        ->and($order->admin_fee)->toBe('56.10')
        ->and($order->seller_earning)->toBe('943.90')
        ->and(DatabaseNotification::where('notifiable_id', $this->seller->id)->exists())->toBeTrue();

    // 2–3. Seller accepts, packs and marks Ready for Pickup: waybill with QR, facility notified.
    $this->actingAs($this->seller)->post("/seller/orders/{$order->id}/accept")->assertSessionHasNoErrors();
    $this->actingAs($this->seller)->post("/seller/orders/{$order->id}/ready")->assertSessionHasNoErrors();
    $parcel = $order->fresh()->shipment;
    expect($parcel->flow)->toBe('hub')->and($parcel->cod_amount)->toBe('1100.00');
    $this->actingAs($this->seller)->get("/seller/orders/{$order->id}/waybill")->assertInertia(fn (Assert $page) => $page->where('waybill.qr', $parcel->qrPayload())->where('waybill.notes', 'Call on arrival'));
    expect(DatabaseNotification::where('notifiable_id', $this->hubStaff->id)->where('data->type', 'parcel.ready')->exists())->toBeTrue()
        ->and($parcel->pickup_partner_id)->toBe($this->pickupPartner->id)
        ->and(DatabaseNotification::where('notifiable_id', $this->pickupPartner->user_id)->where('data->type', 'pickup.requested')->exists())->toBeTrue();

    // 4. The pickup partner's logistics admin assigns a pickup rider; the rider scans at the shop.
    $this->actingAs($this->pickupPartner->owner)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->pickupRider->id])->assertSessionHasNoErrors();
    $this->actingAs($this->pickupRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::PickedUp)
        ->and($order->fresh()->status)->toBe(SellerOrderStatus::Shipping)
        ->and(DatabaseNotification::where('notifiable_id', $this->seller->id)->where('data->type', 'parcel.picked_up')->exists())->toBeTrue();

    // 5–6. At the facility, staff scan it in.
    $this->actingAs($this->hubStaff)->post('/hub/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::ReceivedAtFacility)
        ->and(DatabaseNotification::where('notifiable_id', $this->pickupRider->user_id)->where('data->type', 'parcel.received')->exists())->toBeTrue();

    // 7. Sorted by destination; the covering partner's rider is offered first and assigned.
    $this->actingAs($this->hubStaff)->get("/hub/parcels/{$parcel->id}")->assertInertia(fn (Assert $page) => $page->where('dispatch.type', 'delivery')->where('dispatch.riders.0.id', $this->deliveryRider->id)->where('dispatch.riders.0.covers', true));
    $this->actingAs($this->hubStaff)->post("/hub/parcels/{$parcel->id}/delivery-rider", ['rider_id' => $this->deliveryRider->id])->assertSessionHasNoErrors();

    // 8. The delivery rider scans it out of the facility.
    $this->actingAs($this->deliveryRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::WithDeliveryRider)
        ->and($parcel->fresh()->logistics_partner_id)->toBe($this->deliveryPartner->id)
        ->and(DatabaseNotification::where('notifiable_id', $this->hubStaff->id)->where('data->type', 'parcel.dispatched')->exists())->toBeTrue();

    // 9–10. Delivered; the customer pays ₱1,100.
    $this->actingAs($this->deliveryRider->user)->post('/rider/shift/sign-in');
    $this->actingAs($this->deliveryRider->user)->get("/rider/deliveries/{$parcel->id}")->assertInertia(fn (Assert $page) => $page->where('job.notes', 'Call on arrival')->where('job.dropoff_address.recipient_name', 'Ana Cruz')->where('job.dropoff_address.phone', '09171234567'));
    $this->actingAs($this->deliveryRider->user)->post("/rider/deliveries/{$parcel->id}/status", ['status' => 'out_for_delivery'])->assertSessionHasNoErrors();
    $this->actingAs($this->deliveryRider->user)->post("/rider/deliveries/{$parcel->id}/deliver", ['photo' => UploadedFile::fake()->image('proof.jpg'), 'recipient_name' => 'Ana Cruz', 'amount_collected' => '1100.00'])->assertSessionHasNoErrors();
    expect($parcel->fresh()->status)->toBe(ShipmentStatus::Delivered)
        ->and(DatabaseNotification::where('notifiable_id', $this->customer->id)->where('data->type', 'delivery.done')->exists())->toBeTrue();

    // 11. COD Collected Today on the rider dashboard.
    $this->actingAs($this->deliveryRider->user)->get('/rider/cod')->assertInertia(fn (Assert $page) => $page
        ->where('summary.collectedToday', '1100.00')
        ->where('summary.successfulDeliveries', 1)
        ->where('summary.remainingBalance', '1100.00'));

    // Customer confirms receipt: the order completes; sales and the admin fee are recognised once.
    $this->actingAs($this->customer)->post("/account/orders/{$order->id}/confirm")->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe(SellerOrderStatus::Completed);

    // 12–13. Rider remits to the partner; the partner confirms.
    $this->actingAs($this->deliveryRider->user)->post('/rider/cod/remit', ['amount' => '1100.00'])->assertSessionHasNoErrors();
    $riderRemittance = RiderRemittance::query()->sole();
    expect(DatabaseNotification::where('notifiable_id', $this->deliveryPartner->user_id)->where('data->type', 'remittance.submitted')->exists())->toBeTrue();
    $this->actingAs($this->deliveryPartner->owner)->post("/logistics/remittances/{$riderRemittance->id}/confirm", ['received_amount' => '1100.00'])->assertSessionHasNoErrors();
    expect($parcel->collection->fresh()->status)->toBe(CollectionStatus::Remitted);

    // 14–15. Partner remits to Onetap; an admin confirms.
    $this->actingAs($this->deliveryPartner->owner)->post('/logistics/settlements', ['amount' => '1100.00'])->assertSessionHasNoErrors();
    $settlement = PartnerRemittance::query()->sole();
    expect(DatabaseNotification::where('notifiable_id', $this->admin->id)->where('data->type', 'partner_remittance.submitted')->exists())->toBeTrue();
    $this->actingAs($this->admin)->post("/admin/finance/cod-remittances/{$settlement->id}/confirm", ['received_amount' => '1100.00'])->assertSessionHasNoErrors();
    expect($settlement->fresh()->status)->toBe(RemittanceStatus::Confirmed)
        ->and($parcel->collection->fresh()->status)->toBe(CollectionStatus::RemittedToAdmin)
        ->and(DatabaseNotification::where('notifiable_id', $this->deliveryPartner->user_id)->where('data->type', 'partner_remittance.confirmed')->exists())->toBeTrue();

    // 16. Reconciled: custody chain complete, money in the right buckets, no double counting.
    expect(ParcelCustodyTransfer::where('shipment_id', $parcel->id)->orderBy('id')->pluck('stage')->all())
        ->toBe(['picked_up', 'received_at_facility', 'with_delivery_rider', 'delivered']);

    $sum = fn (TransactionType $type) => number_format((float) Transaction::where('type', $type)->sum('amount'), 2, '.', '');
    expect($sum(TransactionType::SaleEarning))->toBe('1000.00')
        ->and($sum(TransactionType::AdminFee))->toBe('56.10')
        ->and($sum(TransactionType::Remittance))->toBe('1100.00')
        ->and($sum(TransactionType::CodSettlement))->toBe('1100.00');

    $this->actingAs($this->admin)->get('/admin/finance')->assertInertia(fn (Assert $page) => $page
        ->where('allTime.netRevenue', '56.10')
        ->where('allTime.productSales', '1000.00')
        ->where('allTime.adminFees', '56.10')
        ->where('allTime.sellerEarnings', '943.90')
        ->where('allTime.riderFees', '100.00')
        ->where('cod.collected', '1100.00')
        ->where('cod.remittedToAdmin', '1100.00')
        ->where('cod.outstanding', '0.00'));

    $this->actingAs($this->admin)->get('/admin/finance/orders')->assertInertia(fn (Assert $page) => $page
        ->where('orders.data.0.product_price', '1000.00')
        ->where('orders.data.0.rider_fee', '100.00')
        ->where('orders.data.0.cod_collected', '1100.00')
        ->where('orders.data.0.admin_fee', '56.10')
        ->where('orders.data.0.seller_net', '943.90')
        ->where('orders.data.0.logistics_partner', $this->deliveryPartner->name)
        ->where('orders.data.0.pickup_rider', $this->pickupRider->user->name)
        ->where('orders.data.0.delivery_rider', $this->deliveryRider->user->name)
        ->where('orders.data.0.remittance_status', 'remitted_to_admin'));

    // After the hold period, the seller's ₱943.90 becomes available.
    $this->travel(4)->days();
    $this->artisan('onetap:release-earnings')->expectsOutput('Released earnings for 1 order(s).');
    expect($this->shop->balance()->first()->available_balance)->toBe('943.90');
});

test('the tracking stage follows the QR scans on every panel: To Ship → Sorting Facility → Out for Delivery → Successfully Delivered', function () {
    $stageEverywhere = function (string $stage, SellerOrder $order) {
        $this->actingAs($this->customer)->get("/account/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page->where('order.tracking.stage', $stage));
        $this->actingAs($this->seller)->get("/seller/orders?tab={$stage}")->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.tracking.stage', $stage));
        $this->actingAs($this->seller)->get('/seller')->assertInertia(fn (Assert $page) => $page->where("tracking.{$stage}", 1));
        $this->actingAs($this->admin)->get("/admin/orders?tab={$stage}")->assertInertia(fn (Assert $page) => $page->where("counts.{$stage}", 1)->where('orders.data.0.tracking.stage', $stage));
        $this->actingAs($this->admin)->get('/admin')->assertInertia(fn (Assert $page) => $page->where("tracking.{$stage}", 1));
        $this->actingAs($this->hubStaff)->get('/hub')->assertInertia(fn (Assert $page) => $page->where("tracking.{$stage}", 1));
    };

    // To Ship: placed, accepted, packed and marked ready, a pickup rider assigned.
    $this->actingAs($this->customer)->post('/cart/items', ['variation_id' => $this->variation->id, 'quantity' => 4]);
    $this->actingAs($this->customer)->post('/checkout', ['address_id' => $this->address->id, 'payment_method' => 'cod'])->assertSessionHasNoErrors();
    $order = SellerOrder::query()->sole();
    $this->actingAs($this->seller)->post("/seller/orders/{$order->id}/accept");
    $this->actingAs($this->seller)->post("/seller/orders/{$order->id}/ready")->assertSessionHasNoErrors();
    $parcel = $order->fresh()->shipment;
    $this->actingAs($this->pickupPartner->owner)->post("/logistics/shipments/{$parcel->id}/assign", ['rider_id' => $this->pickupRider->id])->assertSessionHasNoErrors();
    $stageEverywhere('to_ship', $order);
    $this->actingAs($this->pickupRider->user)->get('/rider')->assertInertia(fn (Assert $page) => $page->where('tracking.to_ship', 1)->where('jobs.0.tracking.stage', 'to_ship'));

    // Sorting Facility: only once the pickup rider scans the waybill. It shows as incoming, not received.
    $this->actingAs($this->pickupRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
    $stageEverywhere('sorting_facility', $order);
    $this->actingAs($this->customer)->get("/account/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.tracking.label', 'Sorting Facility')
        ->where('order.tracking.detail', 'Picked up from the seller. On the way to the sorting facility.')
        ->where('order.tracking.steps.1.label', 'Sorting Facility'));
    $this->actingAs($this->hubStaff)->get('/hub/parcels?tab=incoming')->assertInertia(fn (Assert $page) => $page->has('parcels.data', 1)->where('parcels.data.0.id', $parcel->id));
    $this->actingAs($this->hubStaff)->get('/hub/parcels?tab=in_facility')->assertInertia(fn (Assert $page) => $page->has('parcels.data', 0));
    $this->actingAs($this->pickupRider->user)->get('/rider')->assertInertia(fn (Assert $page) => $page->where('tracking.sorting_facility', 1));
    $this->actingAs($this->pickupPartner->owner)->get('/logistics')->assertInertia(fn (Assert $page) => $page->where('tracking.sorting_facility', 1)->where('stats.sortingFacility', 1));
    $this->actingAs($this->pickupPartner->owner)->get('/logistics/shipments?tab=sorting_facility')->assertInertia(fn (Assert $page) => $page->has('shipments.data', 1)->where('shipments.data.0.tracking.stage', 'sorting_facility'));
    // After pickup the partner can follow the parcel but no longer change it; the facility takes over.
    $this->actingAs($this->pickupPartner->owner)->get("/logistics/shipments/{$parcel->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('shipment.can.assign', false)
        ->where('shipment.pickup_confirmation.rider_id', $this->pickupRider->id)
        ->where('shipment.pickup_confirmation.method', 'scan'));
    $this->actingAs($this->pickupPartner->owner)->post("/logistics/shipments/{$parcel->id}/unassign", ['reason' => 'x'])->assertForbidden();

    // Received only after the facility scan; still Sorting Facility while it is sorted and a rider is assigned.
    $this->actingAs($this->hubStaff)->post('/hub/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
    $this->actingAs($this->customer)->get("/account/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.tracking.stage', 'sorting_facility')
        ->where('order.tracking.detail', 'Received and scanned in at the sorting facility.'));
    $this->actingAs($this->hubStaff)->get('/hub/parcels?tab=incoming')->assertInertia(fn (Assert $page) => $page->has('parcels.data', 0));
    $this->actingAs($this->pickupRider->user)->get('/rider')->assertInertia(fn (Assert $page) => $page->where('tracking.sorting_facility', 0));
    $this->actingAs($this->hubStaff)->post("/hub/parcels/{$parcel->id}/delivery-rider", ['rider_id' => $this->deliveryRider->id])->assertSessionHasNoErrors();
    $stageEverywhere('sorting_facility', $order);

    // Out for Delivery: when the delivery rider scans it out of the facility.
    $this->actingAs($this->deliveryRider->user)->post('/rider/scan', ['code' => $parcel->qrPayload()])->assertSessionHasNoErrors();
    $stageEverywhere('out_for_delivery', $order);
    $this->actingAs($this->deliveryRider->user)->get('/rider')->assertInertia(fn (Assert $page) => $page->where('tracking.out_for_delivery', 1));
    $this->actingAs($this->deliveryPartner->owner)->get('/logistics')->assertInertia(fn (Assert $page) => $page->where('tracking.out_for_delivery', 1));
    $this->actingAs($this->customer)->get("/account/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.timeline', fn ($timeline) => collect($timeline)->pluck('label')->intersect(['Picked up: on the way to the sorting facility', 'Arrived at the sorting facility', 'Left the sorting facility'])->count() === 3));

    // Successfully Delivered: after the rider records delivery and the COD payment.
    $this->actingAs($this->deliveryRider->user)->post('/rider/shift/sign-in');
    $this->actingAs($this->deliveryRider->user)->post("/rider/deliveries/{$parcel->id}/status", ['status' => 'out_for_delivery'])->assertSessionHasNoErrors();
    $stageEverywhere('out_for_delivery', $order);
    $this->actingAs($this->deliveryRider->user)->post("/rider/deliveries/{$parcel->id}/deliver", ['photo' => UploadedFile::fake()->image('proof.jpg'), 'recipient_name' => 'Ana Cruz', 'amount_collected' => '1100.00'])->assertSessionHasNoErrors();
    $this->actingAs($this->customer)->get("/account/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.tracking.stage', 'delivered')
        ->where('order.tracking.label', 'Successfully Delivered')
        ->where('order.tracking.index', 3));
    $this->actingAs($this->admin)->get('/admin')->assertInertia(fn (Assert $page) => $page->where('tracking.delivered', 1)->where('tracking.out_for_delivery', 0));
    $this->actingAs($this->seller)->get('/seller')->assertInertia(fn (Assert $page) => $page->where('tracking.delivered', 1));
    $this->actingAs($this->deliveryRider->user)->get('/rider')->assertInertia(fn (Assert $page) => $page->where('tracking.delivered', 1)->where('tracking.out_for_delivery', 0));
    $this->actingAs($this->deliveryPartner->owner)->get('/logistics')->assertInertia(fn (Assert $page) => $page->where('tracking.delivered', 1));
    expect($parcel->collection->fresh()->amount_collected)->toBe('1100.00');
});
