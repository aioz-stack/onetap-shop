<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\Shop;
use App\Services\Communication\ChatService;
use App\Support\ChatPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON endpoints behind the floating chat buttons (customer, Seller Center and Admin Panel).
 *
 * Inboxes: `customer` (chats with shops), `shop` (a seller's customer chats), `support` (a seller's
 * requests to the admin team) and `admin` (all sellers' support requests). Customer ↔ seller and
 * seller ↔ admin threads never mix. Every conversation endpoint 404s unless the user is on one of its sides.
 *
 * Clients stay in sync by polling: GET /chat/summary every few seconds for badges, and
 * GET /chat/conversations/{id}?after_id=… while a thread is open.
 */
class ChatController extends Controller
{
    private const IMAGE_RULES = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'];

    public function __construct(private ChatService $chat, private ChatPresenter $present) {}

    /**
     * Unread counts per inbox, plus the newest unread messages (for "new message" pop-ups).
     * Fetching this marks the user's waiting messages as delivered.
     */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->chat->markDelivered($user);
        $unread = $this->chat->unreadByInbox($user);
        $latest = [];

        foreach (array_keys(array_filter($unread)) as $inbox) {
            $messages = $this->chat->unreadQuery($user, $inbox)
                ->select('messages.*')
                ->with(['conversation.shop.sellerProfile:id,user_id', 'sender:id,name'])
                ->orderByDesc('messages.id')
                ->limit(3)
                ->get();

            foreach ($messages as $message) {
                $latest[] = [
                    'id' => $message->id,
                    'inbox' => $inbox,
                    'conversation_id' => $message->conversation_id,
                    'from' => $this->present->message($message, $message->conversation, $user)['sender'],
                    'preview' => $message->body ? mb_strimwidth($message->body, 0, 90, '…') : 'Sent a photo',
                ];
            }
        }

        return response()->json([
            'inboxes' => $this->chat->inboxesFor($user),
            'unread' => $unread,
            'latest' => collect($latest)->sortByDesc('id')->values(),
        ]);
    }

    /**
     * One inbox's conversations, most recent first. Filters: q (search), unread=1, status=open|closed (support).
     */
    public function index(Request $request, string $inbox): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array($inbox, ChatService::INBOXES, true) && $this->chat->canUseInbox($user, $inbox), 403);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'unread' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in(['open', 'closed'])],
        ]);

        $query = $this->chat->inboxQuery($user, $inbox, $validated['q'] ?? null, $validated['status'] ?? null);

        if ($request->boolean('unread')) {
            $ids = $this->chat->unreadQuery($user, $inbox)->distinct()->pluck('c.id');
            $query->whereIn('conversations.id', $ids);
        }

        $page = $query->paginate(30);
        $unread = $this->chat->unreadPerConversation($user, $inbox, $page->getCollection()->pluck('id')->all());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Conversation $conversation) => $this->present->summary($conversation, $user, $inbox, $unread[$conversation->id] ?? 0))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Customers: open (or reopen) the chat with a shop, optionally about a product or one of their orders.
     */
    public function startWithShop(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->chat->canUseInbox($user, 'customer'), 403);
        $validated = $request->validate([
            'shop_id' => ['required', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'seller_order_id' => ['nullable', 'integer'],
        ]);

        $shop = Shop::query()->with('sellerProfile.user')->findOrFail($validated['shop_id']);
        $product = isset($validated['product_id']) ? Product::query()->find($validated['product_id']) : null;
        $order = isset($validated['seller_order_id']) ? SellerOrder::query()->with('order:id,user_id')->find($validated['seller_order_id']) : null;
        $conversation = $this->chat->conversationWith($user, $shop, $product, $order);

        return response()->json(['data' => $this->detail($conversation, $user)], $conversation->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Sellers: open a new support request with the admin team.
     */
    public function startSupport(Request $request): JsonResponse
    {
        $user = $request->user();
        $shop = $this->chat->sellerShop($user);
        abort_unless($shop, 403, 'Your seller account is not active.');
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'body' => ['required_without:image', 'nullable', 'string', 'max:2000'],
            'image' => self::IMAGE_RULES,
        ]);

        $conversation = $this->chat->openSupport($user, $shop, $validated['subject'], $validated['body'] ?? null, $request->file('image'));

        return response()->json(['data' => $this->detail($conversation, $user)], 201);
    }

    /**
     * A thread's messages, oldest first. `after_id` returns only newer ones (polling), `before_id` older ones.
     * With `read=1` (the thread is on screen) the fetched messages are marked read.
     */
    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->chat->authorize($conversation, $user);
        $validated = $request->validate(['after_id' => ['nullable', 'integer', 'min:0'], 'before_id' => ['nullable', 'integer', 'min:1'], 'read' => ['nullable', 'boolean']]);

        $messages = $conversation->messages()
            ->with('sender:id,name')
            ->when(isset($validated['after_id']), fn ($query) => $query->where('id', '>', $validated['after_id'])->oldest('id'))
            ->when(isset($validated['before_id']), fn ($query) => $query->where('id', '<', $validated['before_id'])->latest('id'))
            ->when(! isset($validated['after_id']) && ! isset($validated['before_id']), fn ($query) => $query->latest('id'))
            ->limit(50)
            ->get()
            ->sortBy('id')
            ->values();

        if ($request->boolean('read', true) && ! isset($validated['before_id'])) {
            $this->chat->markRead($conversation, $user, $messages->max('id') ?: null);
        }

        $olderExists = $messages->isNotEmpty() && ! isset($validated['after_id'])
            && $conversation->messages()->where('id', '<', $messages->first()->id)->exists();

        return response()->json(['data' => $this->detail($conversation, $user, withMessages: false) + [
            'messages' => $messages->map(fn (Message $message) => $this->present->message($message, $conversation, $user))->values(),
            'has_older' => $olderExists,
        ]]);
    }

    public function send(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->chat->authorize($conversation, $user);
        $validated = $request->validate([
            'body' => ['required_without:image', 'nullable', 'string', 'max:2000'],
            'image' => self::IMAGE_RULES,
        ]);

        $message = $this->chat->send($conversation, $user, $validated['body'] ?? null, $request->file('image'));

        // Include any automated shop replies triggered by this message.
        $conversation->refresh();
        $created = $conversation->messages()->with('sender:id,name')->where('id', '>=', $message->id)->oldest('id')->get();

        return response()->json(['data' => [
            'messages' => $created->map(fn (Message $item) => $this->present->message($item, $conversation, $user))->values(),
            'conversation' => $this->detail($conversation, $user, withMessages: false),
        ]], 201);
    }

    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        $this->chat->authorize($conversation, $request->user());
        $this->chat->markRead($conversation, $request->user());

        return response()->json(['message' => 'Marked as read.']);
    }

    /**
     * Close or reopen a support request (seller or admin).
     */
    public function status(Request $request, Conversation $conversation): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', Rule::in(['open', 'closed'])]]);
        $this->chat->setSupportStatus($conversation, $request->user(), $validated['status']);

        return response()->json(['data' => $this->detail($conversation->refresh(), $request->user(), withMessages: false)]);
    }

    /**
     * A chat photo, streamed from private storage to the conversation's participants only.
     */
    public function attachment(Request $request, Message $message): Response
    {
        $this->chat->authorize($message->conversation, $request->user());
        $disk = Storage::disk(ChatService::ATTACHMENT_DISK);
        abort_unless($message->attachment_path && $disk->exists($message->attachment_path), 404);

        return $disk->response($message->attachment_path, null, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Conversation $conversation, $user, bool $withMessages = true): array
    {
        $inbox = $this->chat->authorize($conversation, $user);
        $conversation->load(['shop:id,name,slug,logo,seller_profile_id', 'shop.sellerProfile:id,user_id', 'latestMessage', 'product:id,name,slug', 'sellerOrder:id,reference,status,order_id', 'participants:id,name,profile_picture']);

        $data = $this->present->summary($conversation, $user, $inbox, $this->chat->unreadIn($conversation, $user)) + [
            'receipts' => $this->chat->receipts($conversation, $user),
            'related_orders' => $inbox === 'shop' ? $this->relatedOrders($conversation) : [],
        ];

        if ($withMessages) {
            $data['messages'] = [];
            $data['has_older'] = $conversation->messages()->exists();
        }

        return $data;
    }

    /**
     * For sellers: this customer's latest orders from the shop, so chats can be tied to orders.
     *
     * @return list<array<string, mixed>>
     */
    private function relatedOrders(Conversation $conversation): array
    {
        $customerId = $conversation->participants->first(fn ($user) => $user->id !== $conversation->ownerId())?->id;

        if (! $customerId) {
            return [];
        }

        return SellerOrder::query()
            ->where('shop_id', $conversation->shop_id)
            ->whereHas('order', fn ($orders) => $orders->where('user_id', $customerId))
            ->latest('id')
            ->limit(5)
            ->get(['id', 'reference', 'status', 'total', 'created_at'])
            ->map(fn (SellerOrder $order) => $this->present->order($order, 'shop') + ['total' => (string) $order->total, 'created_at' => $order->created_at?->toIso8601String()])
            ->all();
    }
}
