<?php

namespace App\Services\Communication;

use App\Enums\RoleName;
use App\Enums\SellerStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\Shop;
use App\Models\User;
use App\Services\Administration\SettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Chat on two separate channels that share the conversations/messages tables:
 *
 * - `customer_shop` — a customer and a shop owner. One thread per customer per shop.
 * - `seller_support` — a shop owner and the admin support team. One thread per support request.
 *
 * Each signed-in user sees these through "inboxes":
 * - `customer` — the shops this user chats with as a buyer;
 * - `shop`     — the user's own shop's customer chats (sellers);
 * - `support`  — the user's own support requests (sellers);
 * - `admin`    — every seller's support requests (admins).
 *
 * A user's "side" in a conversation decides what they may do and which messages are unread for them:
 * the shop owner is one side; the customer, or the admin team, is the other.
 */
class ChatService
{
    public const INBOXES = ['customer', 'shop', 'support', 'admin'];

    public const ATTACHMENT_DISK = 'local';

    public function __construct(private Notifier $notifier) {}

    // ------------------------------------------------------------------ starting conversations

    /**
     * Open (or reuse) the customer's thread with a shop, remembering which product or order it is about.
     */
    public function conversationWith(User $customer, Shop $shop, ?Product $product = null, ?SellerOrder $order = null): Conversation
    {
        $owner = $shop->sellerProfile?->user;

        if (! $owner) {
            throw ValidationException::withMessages(['shop' => 'This shop cannot receive messages yet.']);
        }

        if ($owner->is($customer)) {
            throw ValidationException::withMessages(['shop' => 'You cannot message your own shop.']);
        }

        // Context must belong to this shop (and the order to this customer): never trust ids from input.
        $product = $product && $product->shop_id === $shop->id ? $product : null;
        $order = $order && $order->shop_id === $shop->id && $order->order?->user_id === $customer->id ? $order : null;

        return DB::transaction(function () use ($customer, $shop, $owner, $product, $order) {
            $conversation = Conversation::query()
                ->where('shop_id', $shop->id)
                ->where('type', Conversation::CUSTOMER_SHOP)
                ->whereHas('participants', fn ($users) => $users->whereKey($customer->id))
                ->lockForUpdate()
                ->first();

            if (! $conversation) {
                // Existing threads stay open, but only active shops take new ones.
                if ($shop->sellerProfile->status !== SellerStatus::Approved) {
                    throw ValidationException::withMessages(['shop' => 'This shop cannot receive messages right now.']);
                }

                $conversation = Conversation::query()->create(['shop_id' => $shop->id, 'type' => Conversation::CUSTOMER_SHOP]);
                $conversation->participants()->attach([$customer->id, $owner->id]);
            }

            if ($product || $order) {
                $conversation->forceFill(array_filter(['product_id' => $product?->id, 'seller_order_id' => $order?->id]))->save();
            }

            return $conversation;
        });
    }

    /**
     * A seller opens a new support request with the admin team.
     */
    public function openSupport(User $seller, Shop $shop, string $subject, ?string $body, ?UploadedFile $image = null): Conversation
    {
        abort_unless($shop->sellerProfile?->user_id === $seller->id, 403);

        $conversation = DB::transaction(function () use ($seller, $shop, $subject, $body, $image) {
            $conversation = Conversation::query()->create([
                'shop_id' => $shop->id,
                'type' => Conversation::SELLER_SUPPORT,
                'subject' => trim($subject),
                'status' => 'open',
            ]);
            $conversation->participants()->attach($seller->id);
            $this->send($conversation, $seller, $body, $image, notify: false);

            return $conversation;
        });

        $this->notifier->supportRequested($conversation);

        return $conversation;
    }

    // ------------------------------------------------------------------ access

    /**
     * Which side of the conversation this user is on, or null if they may not see it.
     * Returns the inbox it belongs to: customer, shop, support or admin.
     */
    public function inboxOf(Conversation $conversation, User $user): ?string
    {
        $ownerId = $conversation->loadMissing('shop.sellerProfile')->ownerId();

        if ($conversation->isSupport()) {
            if ($ownerId === $user->id) {
                return 'support';
            }

            return $user->hasRole(RoleName::Admin) ? 'admin' : null;
        }

        if ($ownerId === $user->id) {
            return 'shop';
        }

        return $conversation->participants()->whereKey($user->id)->exists() ? 'customer' : null;
    }

    /**
     * 404 unless the user may see this conversation (hides whether it exists). Returns the user's inbox.
     */
    public function authorize(Conversation $conversation, User $user): string
    {
        $inbox = $this->inboxOf($conversation, $user);
        abort_if($inbox === null, 404);

        return $inbox;
    }

    /**
     * Kept for older callers: participants (and admins on support threads) only.
     */
    public function assertParticipant(Conversation $conversation, User $user): void
    {
        $this->authorize($conversation, $user);
    }

    /**
     * Whether the user may open this inbox at all.
     */
    public function canUseInbox(User $user, string $inbox): bool
    {
        return match ($inbox) {
            'customer' => $user->hasRole(RoleName::Customer),
            'shop', 'support' => $this->sellerShop($user) !== null,
            'admin' => $user->hasRole(RoleName::Admin),
            default => false,
        };
    }

    /**
     * @return list<string>
     */
    public function inboxesFor(User $user): array
    {
        return array_values(array_filter(self::INBOXES, fn ($inbox) => $this->canUseInbox($user, $inbox)));
    }

    public function sellerShop(User $user): ?Shop
    {
        if (! $user->hasRole(RoleName::Seller)) {
            return null;
        }

        $profile = $user->sellerProfile()->with('shop')->first();

        return $profile && $profile->status === SellerStatus::Approved ? $profile->shop : null;
    }

    // ------------------------------------------------------------------ messages

    /**
     * Post a message (text, an image, or both). Admins replying to a support request join it.
     */
    public function send(Conversation $conversation, User $sender, ?string $body, ?UploadedFile $image = null, bool $notify = true): Message
    {
        $inbox = $this->authorize($conversation, $sender);
        $body = filled($body) ? trim((string) $body) : null;

        if ($body === null && ! $image) {
            throw ValidationException::withMessages(['body' => 'Type a message or attach a photo.']);
        }

        if ($inbox === 'admin') {
            $this->joinAsAdmin($conversation, $sender);
        }

        $path = $image?->store("chat/{$conversation->id}", self::ATTACHMENT_DISK);

        try {
            [$message, $reopened] = DB::transaction(function () use ($conversation, $sender, $body, $path, $image) {
                $isFirstMessage = ! $conversation->messages()->exists();
                $message = $conversation->messages()->create([
                    'user_id' => $sender->id,
                    'body' => $body,
                    'attachment_path' => $path,
                    'attachment_mime' => $path ? $image->getMimeType() : null,
                ]);

                // A seller writing on a closed support request reopens it.
                $reopened = $conversation->isSupport() && $conversation->status === 'closed' && $conversation->ownerId() === $sender->id;
                $conversation->forceFill(['last_message_at' => now()] + ($reopened ? ['status' => 'open'] : []))->save();
                $this->markRead($conversation, $sender);

                if (! $conversation->isSupport()) {
                    $this->autoReply($conversation, $message, $isFirstMessage);
                }

                return [$message, $reopened];
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk(self::ATTACHMENT_DISK)->delete($path);
            }

            throw $exception;
        }

        if ($notify && $conversation->isSupport()) {
            if ($inbox === 'admin') {
                $this->notifier->supportReplied($conversation);
            } elseif ($reopened) {
                $this->notifier->supportRequested($conversation, reopened: true);
            }
        }

        return $message;
    }

    public function setSupportStatus(Conversation $conversation, User $user, string $status): void
    {
        abort_unless($conversation->isSupport() && in_array($status, ['open', 'closed'], true), 404);
        $this->authorize($conversation, $user);
        $conversation->forceFill(['status' => $status])->save();
    }

    // ------------------------------------------------------------------ receipts and unread counts

    /**
     * The user has seen this conversation up to a message (by default, its newest one).
     * Watermarks only move forward.
     */
    public function markRead(Conversation $conversation, User $user, ?int $upToMessageId = null): void
    {
        if ($conversation->isSupport() && $conversation->ownerId() !== $user->id) {
            $this->joinAsAdmin($conversation, $user);
        }

        $upTo = $upToMessageId ?? (int) $conversation->messages()->max('id');
        $pivot = DB::table('conversation_participants')->where('conversation_id', $conversation->id)->where('user_id', $user->id);
        $pivot->clone()->update(['last_read_at' => now()]);

        if ($upTo > 0) {
            $pivot->clone()->where(fn ($older) => $older->whereNull('last_read_message_id')->orWhere('last_read_message_id', '<', $upTo))->update(['last_read_message_id' => $upTo]);
            $pivot->clone()->where(fn ($older) => $older->whereNull('last_delivered_message_id')->orWhere('last_delivered_message_id', '<', $upTo))->update(['last_delivered_message_id' => $upTo]);
        }
    }

    /**
     * The user's client has fetched their unread counts: everything sent to them so far is "delivered".
     */
    public function markDelivered(User $user): void
    {
        if ($user->hasRole(RoleName::Admin)) {
            $this->joinAllSupport($user);
        }

        DB::table('conversation_participants')
            ->where('user_id', $user->id)
            ->update(['last_delivered_message_id' => DB::raw('(select max(m.id) from messages m where m.conversation_id = conversation_participants.conversation_id)')]);
    }

    /**
     * The newest message the other side has received, and the newest they have read (for ✓ / ✓✓ receipts).
     * A message of the viewer's side is "read" when its id ≤ read_id, "delivered" when ≤ delivered_id.
     *
     * @return array{delivered_id: int, read_id: int}
     */
    public function receipts(Conversation $conversation, User $viewer): array
    {
        $ownerId = $conversation->ownerId();
        $query = DB::table('conversation_participants')->where('conversation_id', $conversation->id);

        // The owner's counterpart is everyone else; everyone else's counterpart is the owner.
        $ownerId === $viewer->id ? $query->where('user_id', '!=', $ownerId) : $query->where('user_id', $ownerId);
        $row = $query->selectRaw('max(last_delivered_message_id) as delivered_id, max(last_read_message_id) as read_id')->first();
        $read = (int) ($row?->read_id ?? 0);

        return ['delivered_id' => max($read, (int) ($row?->delivered_id ?? 0)), 'read_id' => $read];
    }

    /**
     * Whether a message was written by the viewer's side (shown on the right). On support threads,
     * every admin counts as one team.
     */
    public function isOutgoing(Message $message, Conversation $conversation, User $viewer): bool
    {
        $ownerId = $conversation->ownerId();

        if ($ownerId === $viewer->id) {
            return $message->user_id === $ownerId;
        }

        return $conversation->isSupport() ? $message->user_id !== $ownerId : $message->user_id === $viewer->id;
    }

    /**
     * Messages from the other side that this user hasn't read, in one inbox.
     *
     * @return Builder<Message>
     */
    public function unreadQuery(User $user, string $inbox): Builder
    {
        $query = Message::query()
            ->join('conversations as c', 'c.id', '=', 'messages.conversation_id')
            ->join('shops as s', 's.id', '=', 'c.shop_id')
            ->join('seller_profiles as sp', 'sp.id', '=', 's.seller_profile_id')
            ->join('conversation_participants as p', fn ($join) => $join->on('p.conversation_id', '=', 'c.id')->where('p.user_id', '=', $user->id))
            ->where(fn ($unread) => $unread->whereNull('p.last_read_message_id')->orWhereColumn('messages.id', '>', 'p.last_read_message_id'));
        $notMine = fn ($messages) => $messages->whereNull('messages.user_id')->orWhere('messages.user_id', '!=', $user->id);

        return match ($inbox) {
            'customer' => $query->where('c.type', Conversation::CUSTOMER_SHOP)->where('sp.user_id', '!=', $user->id)->where($notMine),
            'shop' => $query->where('c.type', Conversation::CUSTOMER_SHOP)->where('sp.user_id', $user->id)->where($notMine),
            'support' => $query->where('c.type', Conversation::SELLER_SUPPORT)->where('sp.user_id', $user->id)->where($notMine),
            'admin' => $query->where('c.type', Conversation::SELLER_SUPPORT)->whereColumn('messages.user_id', 'sp.user_id'),
        };
    }

    /**
     * Unread messages for a user. With no inbox: their customer and shop chats (support is counted separately).
     */
    public function unreadCount(User $user, ?string $inbox = null): int
    {
        if ($inbox === null) {
            return $this->unreadCount($user, 'customer') + $this->unreadCount($user, 'shop');
        }

        if ($inbox === 'admin') {
            $this->joinAllSupport($user);
        }

        return $this->unreadQuery($user, $inbox)->count();
    }

    /**
     * Unread counts for the inboxes this user can open.
     *
     * @return array<string, int>
     */
    public function unreadByInbox(User $user): array
    {
        $counts = [];

        foreach ($this->inboxesFor($user) as $inbox) {
            $counts[$inbox] = $this->unreadCount($user, $inbox);
        }

        return $counts;
    }

    /**
     * Unread messages in one conversation for this user (automated shop replies never hide a customer's message from the seller).
     */
    public function unreadIn(Conversation $conversation, User $user): int
    {
        $inbox = $this->inboxOf($conversation, $user);

        return $inbox ? $this->unreadQuery($user, $inbox)->where('c.id', $conversation->id)->count() : 0;
    }

    /**
     * Unread counts per conversation id, for a page of an inbox.
     *
     * @param  list<int>  $conversationIds
     * @return array<int, int>
     */
    public function unreadPerConversation(User $user, string $inbox, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return $this->unreadQuery($user, $inbox)
            ->whereIn('c.id', $conversationIds)
            ->groupBy('c.id')
            ->selectRaw('c.id as conversation_id, count(*) as unread')
            ->pluck('unread', 'conversation_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    // ------------------------------------------------------------------ inboxes

    /**
     * Conversations in one inbox, most recent first.
     *
     * @return Builder<Conversation>
     */
    public function inboxQuery(User $user, string $inbox, ?string $search = null, ?string $status = null): Builder
    {
        $shopId = in_array($inbox, ['shop', 'support'], true) ? $this->sellerShop($user)?->id : null;
        $term = filled($search) ? '%'.str_replace(['%', '_'], ['\%', '\_'], trim($search)).'%' : null;

        $query = Conversation::query()->with(['shop:id,name,slug,logo,seller_profile_id', 'shop.sellerProfile:id,user_id', 'latestMessage', 'product:id,name,slug', 'sellerOrder:id,reference,status']);

        match ($inbox) {
            'customer' => $query->where('type', Conversation::CUSTOMER_SHOP)
                ->whereHas('participants', fn ($users) => $users->whereKey($user->id))
                ->whereHas('shop.sellerProfile', fn ($profiles) => $profiles->where('user_id', '!=', $user->id))
                ->when($term, fn ($inner) => $inner->whereHas('shop', fn ($shops) => $shops->where('name', 'like', $term))),
            'shop' => $query->where('type', Conversation::CUSTOMER_SHOP)->where('shop_id', $shopId ?? 0)
                ->with('participants:id,name,profile_picture')
                ->when($term, fn ($inner) => $inner->whereHas('participants', fn ($users) => $users->where('users.id', '!=', $user->id)->where('name', 'like', $term))),
            'support' => $query->where('type', Conversation::SELLER_SUPPORT)->where('shop_id', $shopId ?? 0)
                ->when($term, fn ($inner) => $inner->where('subject', 'like', $term)),
            'admin' => $query->where('type', Conversation::SELLER_SUPPORT)
                ->when($term, fn ($inner) => $inner->where(fn ($match) => $match->where('subject', 'like', $term)->orWhereHas('shop', fn ($shops) => $shops->where('name', 'like', $term)))),
        };

        // Only show threads that have a message (an opened-but-empty customer chat stays hidden from the seller).
        return $query
            ->when($inbox === 'shop', fn ($inner) => $inner->whereNotNull('last_message_at'))
            ->when(in_array($status, ['open', 'closed'], true) && in_array($inbox, ['support', 'admin'], true), fn ($inner) => $inner->where('status', $status))
            ->orderByRaw('last_message_at is null')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');
    }

    /**
     * Conversations for a shop inbox, newest first, with the latest message.
     *
     * @return Collection<int, Conversation>
     */
    public function shopInbox(Shop $shop)
    {
        return Conversation::query()
            ->where('shop_id', $shop->id)
            ->where('type', Conversation::CUSTOMER_SHOP)
            ->with(['participants:id,name', 'messages' => fn ($query) => $query->latest('id')->limit(1)])
            ->orderByDesc('last_message_at')
            ->get();
    }

    // ------------------------------------------------------------------ internals

    private function joinAsAdmin(Conversation $conversation, User $admin): void
    {
        $conversation->participants()->syncWithoutDetaching([$admin->id]);
    }

    /**
     * Admins share the support inbox: give this admin a participant row on every support thread,
     * so their own read/delivered state is tracked like anyone else's.
     */
    private function joinAllSupport(User $admin): void
    {
        $now = now();
        $missing = Conversation::query()
            ->where('type', Conversation::SELLER_SUPPORT)
            ->whereDoesntHave('participants', fn ($users) => $users->whereKey($admin->id))
            ->pluck('id');

        if ($missing->isEmpty()) {
            return;
        }

        DB::table('conversation_participants')->insertOrIgnore($missing->map(fn ($id) => [
            'conversation_id' => $id,
            'user_id' => $admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }

    /**
     * Automated shop replies to customer messages:
     * the away message while on vacation, otherwise the off-work message outside working hours
     * (at most once per 12 hours), otherwise the greeting on a new conversation; plus the first
     * keyword reply whose keyword appears in the message.
     */
    private function autoReply(Conversation $conversation, Message $message, bool $isFirstMessage): void
    {
        $shop = $conversation->shop;
        $ownerId = $shop?->sellerProfile?->user_id;

        if (! $shop || ! $ownerId || $message->user_id === $ownerId) {
            return;
        }

        $replies = $shop->autoReplies()->where('is_active', true)->get();
        $text = mb_strtolower((string) $message->body);
        $send = fn (string $body) => $conversation->messages()->create(['user_id' => $ownerId, 'body' => $body, 'is_auto_reply' => true]);
        $offWork = $replies->firstWhere('type', 'off_work');
        $closedNow = $offWork && ! $offWork->isWithinWorkingHours(now()->setTimezone($this->shopTimezone()));

        if ($shop->vacation_mode && ($away = $replies->firstWhere('type', 'offline'))) {
            $send($away->message);
        } elseif ($closedNow) {
            // Outside working hours: tell the customer once per 12 hours, not on every message.
            $recentlySent = $conversation->messages()
                ->where('is_auto_reply', true)
                ->where('body', $offWork->message)
                ->where('created_at', '>=', now()->subHours(12))
                ->exists();

            if (! $recentlySent) {
                $send($offWork->message);
            }
        } elseif ($isFirstMessage && ($greeting = $replies->firstWhere('type', 'greeting'))) {
            $send($greeting->message);
        }

        $keyword = $replies->where('type', 'keyword')->first(fn ($reply) => filled($reply->keyword) && str_contains($text, mb_strtolower($reply->keyword)));

        if ($keyword) {
            $send($keyword->message);
        }
    }

    /**
     * Shops' working hours are local time: the marketplace timezone setting (Asia/Manila by default).
     */
    private function shopTimezone(): string
    {
        $timezone = (string) app(SettingsService::class)->get('general', 'timezone', 'Asia/Manila');

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'Asia/Manila';
    }
}
