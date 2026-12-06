<?php

use App\Enums\CollectionStatus;
use App\Enums\RemittanceStatus;
use App\Enums\SellerOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\TransactionType;
use App\Models\PartnerRemittance;
use App\Models\RiderCollection;
use App\Models\RiderProfile;
use App\Models\RiderRemittance;
use App\Models\SellerOrder;
use App\Models\Shipment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\EarningsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);
    $this->rider = RiderProfile::factory()->create();
    $this->partner = $this->rider->logisticsPartner;
    $this->operator = $this->partner->owner;
    $this->admin = User::factory()->admin()->create();
});

/**
 * A delivered parcel whose COD the rider collected.
 */
function collected(RiderProfile $rider, string $amount = '359.00', string $when = 'now'): RiderCollection
{
    $shipment = Shipment::factory()->status(ShipmentStatus::Delivered)->create(['logistics_partner_id' => $rider->logistics_partner_id, 'cod_amount' => $amount, 'delivered_at' => now()]);

    return RiderCollection::query()->create([
        'shipment_id' => $shipment->id, 'rider_profile_id' => $rider->id, 'amount_due' => $amount, 'amount_collected' => $amount,
        'collected_at' => now()->modify($when), 'status' => CollectionStatus::Collected,
    ]);
}

test('the rider dashboard shows collected, remitted and remaining COD', function () {
    collected($this->rider, '359.00');
    collected($this->rider, '200.00', '-1 day');

    $this->actingAs($this->rider->user)->get('/rider/cod')->assertInertia(fn (Assert $page) => $page
        ->where('summary.collectedToday', '359.00')
        ->where('summary.totalCollected', '559.00')
        ->where('summary.totalRemitted', '0.00')
        ->where('summary.remainingBalance', '559.00')
        ->where('summary.inHand', '559.00'));
});

test('a rider remits selected collections once, with a reference and receipt', function () {
    $first = collected($this->rider, '359.00');
    $second = collected($this->rider, '200.00');

    $this->actingAs($this->rider->user)->post('/rider/cod/remit', ['amount' => '359.00', 'collection_ids' => [$first->id]])->assertSessionHasNoErrors();
    $remittance = RiderRemittance::query()->sole();

    expect($remittance->reference)->toStartWith('RR-')
        ->and($remittance->expected_amount)->toBe('359.00')
        ->and($first->fresh()->rider_remittance_id)->toBe($remittance->id)
        ->and($second->fresh()->rider_remittance_id)->toBeNull();

    // The same collection cannot be remitted again, nor another rider's.
    $this->actingAs($this->rider->user)->post('/rider/cod/remit', ['amount' => '359.00', 'collection_ids' => [$first->id]])->assertSessionHasErrors('collection_ids');
    $foreign = collected(RiderProfile::factory()->create());
    $this->actingAs($this->rider->user)->post('/rider/cod/remit', ['amount' => '359.00', 'collection_ids' => [$foreign->id]])->assertSessionHasErrors('collection_ids');

    $this->actingAs($this->rider->user)->get("/rider/cod/remittances/{$remittance->id}/receipt")->assertInertia(fn (Assert $page) => $page
        ->component('Shared/RemittanceReceipt')
        ->where('receipt.reference', $remittance->reference)
        ->has('receipt.items', 1));
    $this->actingAs(RiderProfile::factory()->create()->user)->get("/rider/cod/remittances/{$remittance->id}/receipt")->assertNotFound();
});

test('partner → admin: only partner-confirmed cash can be remitted, and only an admin can settle it', function () {
    $collection = collected($this->rider, '359.00');

    // Nothing confirmed from riders yet.
    $this->actingAs($this->operator)->post('/logistics/settlements', ['amount' => '359.00'])->assertSessionHasErrors('amount');

    $this->actingAs($this->rider->user)->post('/rider/cod/remit', ['amount' => '359.00']);
    $riderRemittance = RiderRemittance::query()->sole();
    $this->actingAs($this->operator)->post("/logistics/remittances/{$riderRemittance->id}/confirm", ['received_amount' => '359.00']);
    expect($collection->fresh()->status)->toBe(CollectionStatus::Remitted);

    $this->actingAs($this->operator)->get('/logistics/settlements')->assertInertia(fn (Assert $page) => $page
        ->where('summary.outstanding', '359.00')
        ->has('outstanding', 1));

    $this->actingAs($this->operator)->post('/logistics/settlements', ['amount' => '359.00'])->assertSessionHasNoErrors();
    $settlement = PartnerRemittance::query()->sole();
    expect($settlement->reference)->toStartWith('PR-')
        ->and($settlement->status)->toBe(RemittanceStatus::Submitted)
        ->and($collection->fresh()->partner_remittance_id)->toBe($settlement->id)
        ->and($collection->fresh()->status)->toBe(CollectionStatus::Remitted);

    // Submitting again finds nothing new; the partner cannot confirm its own remittance.
    $this->actingAs($this->operator)->post('/logistics/settlements', ['amount' => '359.00'])->assertSessionHasErrors('amount');
    $this->actingAs($this->operator)->post("/admin/finance/cod-remittances/{$settlement->id}/confirm", ['received_amount' => '359.00'])->assertForbidden();

    // Admin counts short: disputed, nothing settled.
    $this->actingAs($this->admin)->post("/admin/finance/cod-remittances/{$settlement->id}/confirm", ['received_amount' => '300.00'])->assertSessionHasNoErrors();
    expect($settlement->fresh()->status)->toBe(RemittanceStatus::Disputed)
        ->and($collection->fresh()->status)->toBe(CollectionStatus::Remitted)
        ->and(Transaction::where('type', TransactionType::CodSettlement)->count())->toBe(0);

    // Resolved and confirmed: settled once.
    $this->actingAs($this->admin)->post("/admin/finance/cod-remittances/{$settlement->id}/confirm", ['received_amount' => '359.00'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post("/admin/finance/cod-remittances/{$settlement->id}/confirm", ['received_amount' => '359.00'])->assertSessionHasErrors('received_amount');

    expect($settlement->fresh()->status)->toBe(RemittanceStatus::Confirmed)
        ->and($collection->fresh()->status)->toBe(CollectionStatus::RemittedToAdmin)
        ->and($collection->fresh()->settled_at)->not->toBeNull()
        ->and(Transaction::where('type', TransactionType::CodSettlement)->sole()->amount)->toBe('359.00')
        ->and(Transaction::where('type', TransactionType::AdminFee)->count())->toBe(0);   // settlement is never revenue

    $this->actingAs($this->admin)->get('/admin/finance/cod-remittances?status=confirmed')->assertInertia(fn (Assert $page) => $page->has('remittances.data', 1));
    $this->actingAs($this->operator)->get("/logistics/settlements/{$settlement->id}/receipt")->assertInertia(fn (Assert $page) => $page->where('receipt.status', 'confirmed')->has('receipt.items', 1));
    $this->actingAs(RiderProfile::factory()->create()->logisticsPartner->owner)->get("/logistics/settlements/{$settlement->id}/receipt")->assertNotFound();
});

test('seller earnings on a COD order are released only after the cash reaches the admin', function () {
    $collection = collected($this->rider, '359.00');
    $order = $collection->shipment->sellerOrder;
    $order->forceFill(['status' => SellerOrderStatus::Completed, 'completed_at' => now()->subDays(5)])->save();
    app(EarningsService::class)->postCompletion($order);

    $this->artisan('onetap:release-earnings')->expectsOutput('Released earnings for 0 order(s).');

    $collection->forceFill(['status' => CollectionStatus::RemittedToAdmin, 'settled_at' => now()])->save();
    $this->artisan('onetap:release-earnings')->expectsOutput('Released earnings for 1 order(s).');
    expect($order->shop->balance()->first()->available_balance)->toBe('283.17');
});

test('admin finance shows COD monitoring and per-order transaction records with filters', function () {
    $collection = collected($this->rider, '359.00', '-1 day');   // still with the rider since yesterday: overdue
    $order = $collection->shipment->sellerOrder;
    $order->shipment->assignments()->create(['rider_profile_id' => $this->rider->id, 'type' => 'pickup', 'status' => 'completed']);
    $other = SellerOrder::factory()->create();

    $this->actingAs($this->admin)->get('/admin/finance')->assertInertia(fn (Assert $page) => $page
        ->where('cod.collected', '359.00')
        ->where('cod.remittedToAdmin', '0.00')
        ->where('cod.outstanding', '359.00')
        ->where('cod.overdue', '359.00')
        ->where('cod.overdueWithRiders', '359.00'));

    $this->actingAs($this->admin)->get('/admin/finance/orders?search='.$order->order->order_number)->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Finance/OrderRecords')
        ->has('orders.data', 1)
        ->where('orders.data.0.product_price', '300.00')
        ->where('orders.data.0.rider_fee', '59.00')
        ->where('orders.data.0.cod_collected', '359.00')
        ->where('orders.data.0.admin_fee', '16.83')
        ->where('orders.data.0.seller_net', '283.17')
        ->where('orders.data.0.logistics_partner', $this->partner->name)
        ->where('orders.data.0.delivery_rider', $this->rider->user->name)
        ->where('orders.data.0.remittance_status', 'collected'));

    $this->actingAs($this->admin)->get("/admin/finance/orders?rider={$this->rider->id}")->assertInertia(fn (Assert $page) => $page->has('orders.data', 1));
    $this->actingAs($this->admin)->get("/admin/finance/orders?partner={$this->partner->id}")->assertInertia(fn (Assert $page) => $page->has('orders.data', 1));
    $this->actingAs($this->admin)->get('/admin/finance/orders?remittance=remitted_to_admin')->assertInertia(fn (Assert $page) => $page->has('orders.data', 0));
    $this->actingAs($this->admin)->get("/admin/finance/orders?shop={$other->shop_id}")->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.id', $other->id));
});
