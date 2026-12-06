<?php

use App\Enums\SellerOrderStatus;
use App\Enums\TransactionDirection;
use App\Enums\TransactionType;
use App\Models\Commission;
use App\Models\SellerOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\EarningsService;
use App\Services\Finance\FinanceReportService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed([RolesAndPermissionsSeeder::class, SystemSettingsSeeder::class]);
    $this->admin = User::factory()->admin()->create();
});

function customerOf(SellerOrder $order): User
{
    return User::findOrFail($order->order->user_id);
}

test('completing an order deducts the admin fee from the seller exactly once and books it as admin revenue', function () {
    $order = SellerOrder::factory()->status(SellerOrderStatus::Delivered)->create(); // ₱300 products + ₱59 rider fee
    $seller = $order->shop->sellerProfile->user;

    $this->actingAs(customerOf($order))->post("/account/orders/{$order->id}/confirm")->assertRedirect();

    // A retried completion (double click, queue retry, second service call) must not post again.
    app(EarningsService::class)->postCompletion($order->fresh());
    app(EarningsService::class)->postCompletion($order->fresh());

    $order->refresh();
    $fees = Transaction::where('type', TransactionType::AdminFee)->get();
    expect($order->status)->toBe(SellerOrderStatus::Completed)
        ->and($order->total)->toBe('359.00')                // customer paid products + rider fee only
        ->and($order->admin_fee_rate)->toBe('5.61')
        ->and($order->admin_fee)->toBe('16.83')             // 300 × 5.61%
        ->and($order->seller_earning)->toBe('283.17')       // 300 − 16.83
        ->and($order->settlement()['state'])->toBe('deducted')
        ->and(Commission::count())->toBe(1)
        ->and($fees)->toHaveCount(1)
        ->and($fees->first()->amount)->toBe('16.83')
        ->and($fees->first()->direction)->toBe(TransactionDirection::Debit)
        ->and($fees->first()->shop_id)->toBe($order->shop_id)
        ->and($fees->first()->reference_type)->toBe($order->getMorphClass())
        ->and($fees->first()->reference_id)->toBe($order->id)
        ->and(Transaction::where('type', TransactionType::SaleEarning)->count())->toBe(1)
        ->and($order->shop->balance()->first()->pending_balance)->toBe('283.17');

    expect(app(FinanceReportService::class)->summary())
        ->adminFees->toBe('16.83')
        ->productSales->toBe('300.00')
        ->sellerEarnings->toBe('283.17')
        ->netRevenue->toBe('16.83');

    $this->actingAs($seller)->get('/seller')->assertInertia(fn (Assert $page) => $page
        ->where('stats.totalSales', '300.00')
        ->where('stats.adminFees', '16.83')
        ->where('stats.netEarnings', '283.17')
        ->where('stats.pendingBalance', '283.17')
        ->where('stats.availableBalance', '0.00')
        ->where('stats.completedOrders', 1)
        ->where('stats.cancelledOrders', 0));

    $this->actingAs($this->admin)->get('/admin')->assertInertia(fn (Assert $page) => $page
        ->where('stats.revenue', '16.83')
        ->where('stats.productSales', '300.00')
        ->where('stats.adminFees', '16.83')
        ->where('stats.sellerEarnings', '283.17')
        ->where('stats.completedOrders', 1)
        ->has('recentTransactions', 2));
});

test('orders that are not completed record no sale, earning or admin revenue', function () {
    foreach ([SellerOrderStatus::Pending, SellerOrderStatus::Processing, SellerOrderStatus::Shipping, SellerOrderStatus::Delivered] as $status) {
        $order = SellerOrder::factory()->status($status)->create();
        app(EarningsService::class)->postCompletion($order);
        expect($order->fresh()->settlement()['state'])->toBe('pending');
    }

    expect(Transaction::count())->toBe(0)
        ->and(Commission::count())->toBe(0)
        ->and(app(FinanceReportService::class)->summary()['adminFees'])->toBe('0.00');

    $this->actingAs($this->admin)->get('/admin')->assertInertia(fn (Assert $page) => $page->where('stats.revenue', '0.00')->where('stats.adminFees', '0.00'));
});

test('a cancelled order returns its stock and never charges the admin fee', function () {
    $order = SellerOrder::factory()->create();
    $variation = $order->items()->first()->variation;
    $seller = $order->shop->sellerProfile->user;
    expect($variation->fresh()->reserved)->toBe(2);

    $this->actingAs(customerOf($order))->post("/account/orders/{$order->id}/cancel", ['reason' => 'Changed my mind'])->assertRedirect();
    app(EarningsService::class)->postCompletion($order->fresh());

    $order->refresh();
    expect($order->status)->toBe(SellerOrderStatus::Cancelled)
        ->and($variation->fresh()->reserved)->toBe(0)
        ->and($variation->fresh()->stock)->toBe(20)
        ->and($order->settlement())->toMatchArray(['state' => 'waived'])
        ->and(Transaction::count())->toBe(0)
        ->and(Commission::count())->toBe(0);

    $this->actingAs($seller)->get('/seller')->assertInertia(fn (Assert $page) => $page
        ->where('stats.totalSales', '0.00')
        ->where('stats.adminFees', '0.00')
        ->where('stats.netEarnings', '0.00')
        ->where('stats.cancelledOrders', 1));

    $this->actingAs($this->admin)->get('/admin')->assertInertia(fn (Assert $page) => $page->where('stats.adminFees', '0.00')->where('stats.cancelledOrders', 1));
});
