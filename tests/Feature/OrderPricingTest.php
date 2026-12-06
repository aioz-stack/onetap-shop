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

test('the standard formula is products + 5.61% admin fee + rider fee', function () {
    expect($this->pricing->adminFeeRate())->toBe('5.61')
        ->and($this->pricing->quote('1000.00', '59.00'))->toBe([
            'items_subtotal' => '1000.00',
            'admin_fee_rate' => '5.61',
            'admin_fee' => '56.10',
            'rider_fee' => '59.00',
            'discount' => '0.00',
            'total' => '1115.10',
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

test('vouchers come off the total but never change the admin fee base', function () {
    $quote = $this->pricing->quote('400.00', '59.00', '50.00');

    expect($quote['admin_fee'])->toBe('22.44')
        ->and($quote['total'])->toBe('431.44');
});

test('combining shops sums per-shop fees so the order equals its parts', function () {
    $a = $this->pricing->quote('300.00', '59.00');
    $b = $this->pricing->quote('450.00', '59.00');

    expect($this->pricing->combine([$a, $b]))->toBe([
        'items_subtotal' => '750.00',
        'admin_fee' => '42.08',
        'rider_fee' => '118.00',
        'discount' => '0.00',
        'total' => '910.08',
    ]);
});

test('the rate is a setting, and placed orders keep the rate they were priced at', function () {
    $order = SellerOrder::factory()->status(SellerOrderStatus::Delivered)->create();
    app(SettingsService::class)->set('finance', 'admin_fee_rate', '7.00');

    expect($this->pricing->adminFeeRate())->toBe('7.00')
        ->and($this->pricing->breakdown($order->fresh()))->toBe([
            'items_subtotal' => '300.00',
            'admin_fee_rate' => '5.61',
            'admin_fee' => '16.83',
            'rider_fee' => '59.00',
            'discount' => '0.00',
            'total' => '375.83',
        ]);
});

test('refunds return the admin fee on the refunded products, never more than was charged', function () {
    $order = SellerOrder::factory()->status(SellerOrderStatus::Delivered)->create();

    expect($this->pricing->refundableAdminFee($order, '300.00'))->toBe('16.83')
        ->and($this->pricing->refundableAdminFee($order, '100.00'))->toBe('5.61')
        ->and($this->pricing->refundableAdminFee($order, '299.99'))->toBe('16.83');
});
