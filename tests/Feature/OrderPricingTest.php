<?php

use App\Enums\SellerOrderStatus;
use App\Models\SellerOrder;
use App\Services\Administration\SettingsService;
use App\Services\Ordering\OrderPricingService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->pricing = app(OrderPricingService::class);
});

test('the customer pays products + rider fee; the seller pays the 5.61% admin fee', function () {
    expect($this->pricing->adminFeeRate())->toBe('5.61')
        ->and($this->pricing->quote('1000.00', '59.00'))->toBe([
            'items_subtotal' => '1000.00',
            'rider_fee' => '59.00',
            'discount' => '0.00',
            'total' => '1059.00',
            'admin_fee_rate' => '5.61',
            'admin_fee' => '56.10',
            'seller_discount' => '0.00',
            'seller_earning' => '943.90',
        ]);
});

test('the admin fee rounds half-up to the centavo without float drift', function () {
    expect($this->pricing->adminFee('250.00'))->toBe('14.03')   // 14.025
        ->and($this->pricing->adminFee('450.00'))->toBe('25.25')  // 25.245
        ->and($this->pricing->adminFee('0.10'))->toBe('0.01')     // 0.00561
        ->and($this->pricing->adminFee('0.08'))->toBe('0.00')     // 0.004488
        ->and($this->pricing->adminFee('0.00'))->toBe('0.00')
        ->and($this->pricing->adminFee('99999.99'))->toBe('5610.00')
        ->and(Money::round('-1.005'))->toBe('-1.01');
});

test('shop vouchers lower the customer total and the seller earning; platform vouchers only the total', function () {
    $shopVoucher = $this->pricing->quote('400.00', '59.00', '50.00');
    $platformVoucher = $this->pricing->quote('400.00', '59.00', '50.00', null, '0.00');

    expect($shopVoucher['total'])->toBe('409.00')
        ->and($shopVoucher['admin_fee'])->toBe('22.44')         // always on the full product total
        ->and($shopVoucher['seller_earning'])->toBe('327.56')
        ->and($platformVoucher['total'])->toBe('409.00')
        ->and($platformVoucher['seller_earning'])->toBe('377.56');
});

test('combining shops sums per-shop amounts so the order equals its parts', function () {
    $a = $this->pricing->quote('300.00', '59.00');
    $b = $this->pricing->quote('450.00', '59.00');

    expect($this->pricing->combine([$a, $b]))->toBe([
        'items_subtotal' => '750.00',
        'rider_fee' => '118.00',
        'discount' => '0.00',
        'total' => '868.00',
        'admin_fee' => '42.08',
    ]);
});

test('customers never see the admin fee; sellers see it deducted, at the rate the order was placed with', function () {
    $order = SellerOrder::factory()->status(SellerOrderStatus::Delivered)->create();
    app(SettingsService::class)->set('finance', 'admin_fee_rate', '7.00');

    expect($this->pricing->adminFeeRate())->toBe('7.00')
        ->and($order->fresh()->pricing())->toBe(['items_subtotal' => '300.00', 'rider_fee' => '59.00', 'discount' => '0.00', 'total' => '359.00'])
        ->and($order->fresh()->settlement())->toBe([
            'items_subtotal' => '300.00',
            'admin_fee_rate' => '5.61',
            'admin_fee' => '16.83',
            'seller_discount' => '0.00',
            'commission' => '0.00',
            'seller_earning' => '283.17',
            'state' => 'pending',
        ]);
});
