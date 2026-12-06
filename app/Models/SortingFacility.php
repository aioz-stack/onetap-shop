<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A sorting facility (hub). Parcels are scanned in from pickup riders and out to delivery riders here.
 * The facility itself is the custodian, so any of its staff can receive and dispatch parcels.
 */
class SortingFacility extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'code', 'phone', 'street', 'barangay', 'city', 'province', 'is_active'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /**
     * @return HasMany<Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    /**
     * Parcels physically inside the facility right now.
     *
     * @return MorphMany<Shipment, $this>
     */
    public function parcelsInCustody(): MorphMany
    {
        return $this->morphMany(Shipment::class, 'custodian');
    }

    public function address(): string
    {
        return collect([$this->street, $this->barangay, $this->city, $this->province])->filter()->implode(', ');
    }

    /**
     * The facility new hub-flow parcels go to. Null means no facility is set up, so parcels use the direct flow.
     */
    public static function primary(): ?self
    {
        return self::query()->where('is_active', true)->orderBy('id')->first();
    }
}
