<?php

namespace App\Models;

use App\Enums\ShipmentStatus;
use App\Support\OrderTracking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Shipment extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tracking_number',
        'waybill_token',
        'seller_order_id',
        'logistics_partner_id',
        'sorting_facility_id',
        'pickup_partner_id',
        'status',
        'flow',
        'custodian_type',
        'custodian_id',
        'received_at_facility_at',
        'pickup_address',
        'dropoff_address',
        'cod_amount',
        'delivery_fee',
        'attempts',
        'scheduled_at',
        'picked_up_at',
        'delivered_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'pickup_address' => 'array',
            'dropoff_address' => 'array',
            'cod_amount' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'scheduled_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'received_at_facility_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @var list<string>
     */
    protected $hidden = ['waybill_token'];

    /**
     * Parcels in one ShipmentStatus::tabs() tab (or a tab-shaped definition).
     *
     * @param  Builder<Shipment>  $query
     * @param  array{statuses: list<ShipmentStatus>, flow?: string}  $definition
     */
    public function scopeInTab(Builder $query, array $definition): void
    {
        $query->whereIn('status', $definition['statuses'])
            ->when($definition['flow'] ?? null, fn ($inner, $flow) => $inner->where('flow', $flow));
    }

    /**
     * Parcels a logistics partner handles: delivering them, or (hub flow) having picked them up.
     *
     * @param  Builder<Shipment>  $query
     */
    public function scopeForPartner(Builder $query, int $partnerId): void
    {
        $query->where(fn ($inner) => $inner->where('logistics_partner_id', $partnerId)->orWhere('pickup_partner_id', $partnerId));
    }

    /**
     * The tracking stage every panel shows (To Ship → Sorting Facility → Out for Delivery → Successfully Delivered).
     *
     * @return array<string, mixed>
     */
    public function tracking(): array
    {
        return OrderTracking::forShipment($this);
    }

    public function isHubFlow(): bool
    {
        return $this->flow === ShipmentStatus::FLOW_HUB;
    }

    public function canMoveTo(ShipmentStatus $next): bool
    {
        return $this->status->canTransitionTo($next, $this->flow ?? ShipmentStatus::FLOW_DIRECT);
    }

    /**
     * What the waybill QR code encodes. The random token makes codes impossible to guess from a tracking number.
     */
    public function qrPayload(): string
    {
        return self::QR_PREFIX.$this->tracking_number.':'.$this->waybill_token;
    }

    public const QR_PREFIX = 'ONETAP-WB:';

    /**
     * @return BelongsTo<SortingFacility, $this>
     */
    public function sortingFacility(): BelongsTo
    {
        return $this->belongsTo(SortingFacility::class);
    }

    /**
     * @return BelongsTo<LogisticsPartner, $this>
     */
    public function pickupPartner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class, 'pickup_partner_id');
    }

    /**
     * Who physically holds the parcel right now: a shop, a rider, a sorting facility or the customer.
     *
     * @return MorphTo<Model, $this>
     */
    public function custodian(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<ParcelCustodyTransfer, $this>
     */
    public function custodyTransfers(): HasMany
    {
        return $this->hasMany(ParcelCustodyTransfer::class);
    }

    /**
     * @return BelongsTo<SellerOrder, $this>
     */
    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(SellerOrder::class);
    }

    /**
     * @return BelongsTo<LogisticsPartner, $this>
     */
    public function logisticsPartner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    /**
     * @return HasMany<ShipmentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class);
    }

    /**
     * @return HasMany<ShipmentStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(ShipmentStatusHistory::class);
    }

    /**
     * @return HasMany<DeliveryAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(DeliveryAssignment::class);
    }

    /**
     * @return HasOne<DeliveryProof, $this>
     */
    public function proof(): HasOne
    {
        return $this->hasOne(DeliveryProof::class);
    }

    /**
     * @return HasOne<RiderCollection, $this>
     */
    public function collection(): HasOne
    {
        return $this->hasOne(RiderCollection::class);
    }
}
