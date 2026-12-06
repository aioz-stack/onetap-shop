<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One permanent row per change of custody (a QR scan or a recorded handover). Never updated or deleted.
 */
class ParcelCustodyTransfer extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'shipment_id', 'stage', 'from_custodian_type', 'from_custodian_id', 'to_custodian_type', 'to_custodian_id',
        'scanned_by', 'method', 'lat', 'lng', 'note', 'scanned_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['scanned_at' => 'datetime', 'lat' => 'decimal:7', 'lng' => 'decimal:7'];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function fromCustodian(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function toCustodian(): MorphTo
    {
        return $this->morphTo();
    }
}
