<?php

namespace App\Models;

use App\Enums\SellerOrderStatus;
use App\Services\Ordering\OrderPricingService;
use App\Support\OrderTracking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SellerOrder extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'shop_id',
        'reference',
        'status',
        'items_subtotal',
        'admin_fee_rate',
        'admin_fee',
        'shipping_fee',
        'discount',
        'voucher_id',
        'total',
        'commission_rate',
        'commission_amount',
        'seller_earning',
        'cancelled_reason',
        'cancelled_by',
        'paid_at',
        'shipped_at',
        'delivered_at',
        'completed_at',
        'earnings_released_at',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SellerOrderStatus::class,
            'items_subtotal' => 'decimal:2',
            'admin_fee_rate' => 'decimal:2',
            'admin_fee' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
            'commission_rate' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'seller_earning' => 'decimal:2',
            'paid_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'completed_at' => 'datetime',
            'earnings_released_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * What the customer pays (products, rider fee, voucher, total). Never includes the seller's admin fee.
     *
     * @return array{items_subtotal: string, rider_fee: string, discount: string, total: string}
     */
    public function pricing(): array
    {
        return app(OrderPricingService::class)->customerBreakdown($this);
    }

    /**
     * The seller's side: product total, admin fee, shop-funded voucher and earning.
     *
     * @return array{items_subtotal: string, admin_fee_rate: string, admin_fee: string, seller_discount: string, commission: string, seller_earning: string}
     */
    public function settlement(): array
    {
        return app(OrderPricingService::class)->sellerBreakdown($this);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    /**
     * Orders in one of the order tabs (SellerOrderStatus::tabs(), or a legacy key). Unknown keys filter nothing.
     *
     * @param  Builder<SellerOrder>  $query
     */
    public function scopeInTab(Builder $query, string $tab): void
    {
        $definition = SellerOrderStatus::tabs()[$tab] ?? SellerOrderStatus::LEGACY_TABS[$tab] ?? null;

        if (! $definition) {
            return;
        }

        isset($definition['stage'])
            ? OrderTracking::whereOrderStage($query, $definition['stage'])
            : $query->whereIn('status', $definition['statuses']);
    }

    /**
     * The tracking stage shown in every panel (To Ship → Sorting Facility → Out for Delivery → Successfully Delivered).
     *
     * @return array<string, mixed>
     */
    public function tracking(): array
    {
        return OrderTracking::forOrder($this);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    /**
     * @return HasOne<Shipment, $this>
     */
    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class);
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * @return HasOne<Commission, $this>
     */
    public function commission(): HasOne
    {
        return $this->hasOne(Commission::class);
    }

    /**
     * @return BelongsTo<Voucher, $this>
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }
}
