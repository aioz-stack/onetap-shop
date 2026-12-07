<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A chat thread. Two separate channels share this table:
 * - `customer_shop`: one customer and the shop owner (one thread per customer per shop);
 * - `seller_support`: a shop owner and the admin support team (one thread per support request).
 */
class Conversation extends Model
{
    /** Customer ↔ seller chat about a shop. */
    public const CUSTOMER_SHOP = 'customer_shop';

    /** Seller ↔ admin support team. */
    public const SELLER_SUPPORT = 'seller_support';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'shop_id',
        'product_id',
        'seller_order_id',
        'type',
        'subject',
        'status',
        'last_message_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * The product the customer last opened this chat from.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * The order the customer last opened this chat from.
     *
     * @return BelongsTo<SellerOrder, $this>
     */
    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(SellerOrder::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'conversation_participants')->withPivot('last_read_at', 'last_read_message_id', 'last_delivered_message_id')->withTimestamps();
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * @return HasOne<Message, $this>
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    public function isSupport(): bool
    {
        return $this->type === self::SELLER_SUPPORT;
    }

    /**
     * The shop owner's account: the seller side of both channels.
     */
    public function ownerId(): ?int
    {
        return $this->shop?->sellerProfile?->user_id;
    }
}
