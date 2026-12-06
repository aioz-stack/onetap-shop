<?php

namespace App\Models;

use App\Enums\RemittanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A logistics partner handing its riders' COD cash to the marketplace. Only an administrator can confirm it.
 */
class PartnerRemittance extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference', 'logistics_partner_id', 'remittance_date', 'expected_amount', 'remitted_amount', 'discrepancy',
        'status', 'submitted_by', 'confirmed_by', 'confirmed_at', 'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'remittance_date' => 'date',
            'expected_amount' => 'decimal:2',
            'remitted_amount' => 'decimal:2',
            'discrepancy' => 'decimal:2',
            'status' => RemittanceStatus::class,
            'confirmed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LogisticsPartner, $this>
     */
    public function logisticsPartner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    /**
     * @return HasMany<RiderCollection, $this>
     */
    public function collections(): HasMany
    {
        return $this->hasMany(RiderCollection::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
