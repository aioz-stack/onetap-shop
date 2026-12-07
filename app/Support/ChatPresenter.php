<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\SellerOrder;
use App\Models\User;
use App\Services\Communication\ChatService;

/**
 * The JSON shape of conversations and messages, shared by the web chat widget and the mobile API.
 * Titles depend on who is looking: customers see the shop, sellers see the customer,
 * sellers' support threads show the subject, admins see the shop and subject.
 */
class ChatPresenter
{
    public function __construct(private ChatService $chat) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Conversation $conversation, User $viewer, string $inbox, int $unread = 0): array
    {
        $shop = $conversation->shop;
        $customer = $inbox === 'shop' ? $this->customerOf($conversation) : null;
        $last = $conversation->latestMessage;

        [$title, $subtitle, $avatar] = match ($inbox) {
            'customer' => [$shop?->name ?? 'Shop', 'Seller', $this->storageUrl($shop?->logo)],
            'shop' => [$customer?->name ?? 'Customer', 'Customer', $this->storageUrl($customer?->profile_picture)],
            'support' => [$conversation->subject ?? 'Support request', 'Onetap Support', null],
            'admin' => [$shop?->name ?? 'Seller', $conversation->subject ?? 'Support request', $this->storageUrl($shop?->logo)],
        };

        return [
            'id' => $conversation->id,
            'inbox' => $inbox,
            'channel' => $conversation->type,
            'title' => $title,
            'subtitle' => $subtitle,
            'avatar_url' => $avatar,
            'subject' => $conversation->subject,
            'status' => $conversation->isSupport() ? $conversation->status : null,
            'shop' => $shop ? ['id' => $shop->id, 'name' => $shop->name, 'slug' => $shop->slug] : null,
            'customer' => $customer ? ['id' => $customer->id, 'name' => $customer->name] : null,
            'product' => $conversation->product ? ['id' => $conversation->product->id, 'name' => $conversation->product->name, 'slug' => $conversation->product->slug] : null,
            'order' => $conversation->sellerOrder ? $this->order($conversation->sellerOrder, $inbox) : null,
            'last_message' => $last ? [
                'id' => $last->id,
                'preview' => $last->body ?? ($last->attachment_path ? 'Photo' : ''),
                'has_image' => (bool) $last->attachment_path,
                'outgoing' => $this->chat->isOutgoing($last, $conversation, $viewer),
                'created_at' => $last->created_at?->toIso8601String(),
            ] : null,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'unread_count' => $unread,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function message(Message $message, Conversation $conversation, User $viewer): array
    {
        $outgoing = $this->chat->isOutgoing($message, $conversation, $viewer);
        $sender = $message->sender;

        return [
            'id' => $message->id,
            'body' => $message->body,
            'image_url' => self::attachmentUrl($message),
            'mine' => $message->user_id === $viewer->id,
            'outgoing' => $outgoing,
            // Admin replies show as "Onetap Support" to sellers; admins see which colleague answered.
            'sender' => $this->senderName($message, $conversation, $viewer),
            'sender_is_admin' => $conversation->isSupport() && $message->user_id !== $conversation->ownerId(),
            'auto_reply' => $message->is_auto_reply,
            'created_at' => $message->created_at?->toIso8601String(),
        ] + ($sender ? [] : ['sender_removed' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    public function order(SellerOrder $order, string $inbox): array
    {
        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status?->value,
            'status_label' => $order->status?->label(),
            'url' => match ($inbox) {
                'shop' => "/seller/orders/{$order->id}",
                'customer' => "/account/orders/{$order->id}",
                default => null,
            },
        ];
    }

    /**
     * Photos are served only to signed-in participants: through the session on the web, the bearer token in the apps.
     */
    public static function attachmentUrl(Message $message): ?string
    {
        if (! $message->attachment_path) {
            return null;
        }

        return request()->is('api/*') ? route('api.v1.chats.attachment', $message) : route('chat.attachment', $message);
    }

    private function senderName(Message $message, Conversation $conversation, User $viewer): string
    {
        $ownerId = $conversation->ownerId();

        if ($conversation->isSupport() && $message->user_id !== $ownerId) {
            return $ownerId === $viewer->id ? 'Onetap Support' : ($message->sender?->name ?? 'Support team');
        }

        if ($message->user_id === $ownerId) {
            return $conversation->shop?->name ?? 'Seller';
        }

        return $message->sender?->name ?? 'Former user';
    }

    private function customerOf(Conversation $conversation): ?User
    {
        $ownerId = $conversation->ownerId();
        $participants = $conversation->relationLoaded('participants') ? $conversation->participants : $conversation->participants()->get(['users.id', 'name', 'profile_picture']);

        return $participants->first(fn (User $user) => $user->id !== $ownerId);
    }

    private function storageUrl(?string $path): ?string
    {
        return $path ? asset('storage/'.$path) : null;
    }
}
