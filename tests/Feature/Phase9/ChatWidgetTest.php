<?php

use App\Models\Conversation;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\Alert;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $this->shop = Shop::factory()->create();
    $this->seller = $this->shop->sellerProfile->user;
    $this->customer = User::factory()->customer()->create();
    $this->admin = User::factory()->admin()->create();
});

function startShopChat($test, array $extra = []): int
{
    return $test->actingAs($test->customer)->postJson('/chat/shops', ['shop_id' => $test->shop->id] + $extra)->assertSuccessful()->json('data.id');
}

test('customer and seller exchange text and photo messages with receipts and unread badges', function () {
    $id = startShopChat($this);

    $this->actingAs($this->customer)->post("/chat/conversations/{$id}/messages", ['body' => 'Is this available?'], ['Accept' => 'application/json'])->assertCreated();
    $this->actingAs($this->customer)->post("/chat/conversations/{$id}/messages", ['image' => UploadedFile::fake()->image('item.jpg')], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.messages.0.outgoing', true);

    // The photo sits on the private disk.
    $path = Conversation::find($id)->messages()->whereNotNull('attachment_path')->value('attachment_path');
    Storage::disk('local')->assertExists($path);

    // Seller's badges: 2 unread in the shop inbox, none in customer/support.
    $this->actingAs($this->seller)->getJson('/chat/summary')->assertOk()
        ->assertJsonPath('unread.shop', 2)->assertJsonPath('unread.support', 0)
        ->assertJsonPath('latest.0.inbox', 'shop')->assertJsonPath('latest.0.from', $this->customer->name);

    // Fetching the summary delivered them: the customer sees ✓✓ delivered but not read.
    $receipts = $this->actingAs($this->customer)->getJson("/chat/conversations/{$id}")->json('data.receipts');
    $lastId = Conversation::find($id)->messages()->max('id');
    expect($receipts['delivered_id'])->toBe($lastId)->and($receipts['read_id'])->toBe(0);

    // Seller opens the thread: read.
    $this->actingAs($this->seller)->getJson('/chat/inbox/shop')->assertOk()->assertJsonPath('data.0.title', $this->customer->name)->assertJsonPath('data.0.unread_count', 2);
    $this->actingAs($this->seller)->getJson("/chat/conversations/{$id}")->assertOk()->assertJsonCount(2, 'data.messages')->assertJsonPath('data.messages.1.image_url', route('chat.attachment', Conversation::find($id)->messages()->max('id')));
    expect($this->actingAs($this->customer)->getJson("/chat/conversations/{$id}")->json('data.receipts.read_id'))->toBe($lastId);

    $this->actingAs($this->seller)->postJson("/chat/conversations/{$id}/messages", ['body' => 'Yes!'])->assertCreated();
    $this->actingAs($this->customer)->getJson('/chat/summary')->assertJsonPath('unread.customer', 1);

    // Photos are served to participants only.
    $message = Conversation::find($id)->messages()->whereNotNull('attachment_path')->first();
    $this->actingAs($this->seller)->get("/chat/attachments/{$message->id}")->assertOk();
    $this->actingAs(User::factory()->customer()->create())->get("/chat/attachments/{$message->id}")->assertNotFound();
});

test('a chat opened from a product or order keeps that context', function () {
    $product = Product::factory()->create(['shop_id' => $this->shop->id]);
    $order = SellerOrder::factory()->create(['shop_id' => $this->shop->id]);
    $order->order->update(['user_id' => $this->customer->id]);

    $id = startShopChat($this, ['product_id' => $product->id]);
    $this->actingAs($this->customer)->postJson('/chat/shops', ['shop_id' => $this->shop->id, 'seller_order_id' => $order->id])->assertOk()->assertJsonPath('data.id', $id);
    $this->actingAs($this->customer)->postJson("/chat/conversations/{$id}/messages", ['body' => 'About my order'])->assertCreated();

    $this->actingAs($this->seller)->getJson("/chat/conversations/{$id}")->assertOk()
        ->assertJsonPath('data.product.id', $product->id)
        ->assertJsonPath('data.order.reference', $order->reference)
        ->assertJsonPath('data.related_orders.0.id', $order->id);

    // Another shop's product is ignored.
    $foreign = Product::factory()->create();
    $this->actingAs($this->customer)->postJson('/chat/shops', ['shop_id' => $this->shop->id, 'product_id' => $foreign->id])->assertOk()->assertJsonPath('data.product.id', $product->id);
});

test('seller support requests go to the admin team and stay separate from customer chats', function () {
    Notification::fake();
    $customerChat = startShopChat($this);
    $this->actingAs($this->customer)->postJson("/chat/conversations/{$customerChat}/messages", ['body' => 'Hi shop'])->assertCreated();

    $id = $this->actingAs($this->seller)->post('/chat/support', ['subject' => 'Payout delayed', 'body' => 'My withdrawal is pending for 5 days.'], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.inbox', 'support')->assertJsonPath('data.status', 'open')->json('data.id');
    Notification::assertSentTo($this->admin, Alert::class, fn (Alert $alert) => $alert->type === 'support.requested');

    // The seller's customer inbox has only the customer chat; the support inbox only the request.
    $this->actingAs($this->seller)->getJson('/chat/inbox/shop')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $customerChat);
    $this->actingAs($this->seller)->getJson('/chat/inbox/support')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Payout delayed');
    $this->actingAs($this->seller)->getJson('/chat/inbox/customer')->assertJsonCount(0, 'data');

    // Admins see it, unread, and reply as "Onetap Support".
    $this->actingAs($this->admin)->getJson('/chat/summary')->assertJsonPath('unread.admin', 1);
    $this->actingAs($this->admin)->getJson('/chat/inbox/admin')->assertJsonPath('data.0.title', $this->shop->name)->assertJsonPath('data.0.unread_count', 1);
    $this->actingAs($this->admin)->postJson("/chat/conversations/{$id}/messages", ['body' => 'Looking into it now.'])->assertCreated();
    Notification::assertSentTo($this->seller, Alert::class, fn (Alert $alert) => $alert->type === 'support.replied');

    $this->actingAs($this->seller)->getJson('/chat/summary')->assertJsonPath('unread.support', 1)->assertJsonPath('unread.shop', 1);
    $this->actingAs($this->seller)->getJson("/chat/conversations/{$id}")->assertJsonPath('data.messages.1.sender', 'Onetap Support')->assertJsonPath('data.messages.1.outgoing', false);

    // Closing and reopening.
    $this->actingAs($this->admin)->patchJson("/chat/conversations/{$id}/status", ['status' => 'closed'])->assertJsonPath('data.status', 'closed');
    $this->actingAs($this->seller)->postJson("/chat/conversations/{$id}/messages", ['body' => 'Still not received.'])->assertCreated();
    expect(Conversation::find($id)->status)->toBe('open');

    // Customers and other sellers cannot reach support threads; customers can't use support or admin inboxes.
    $this->actingAs($this->customer)->getJson("/chat/conversations/{$id}")->assertNotFound();
    $this->actingAs(Shop::factory()->create()->sellerProfile->user)->getJson("/chat/conversations/{$id}")->assertNotFound();
    $this->actingAs($this->customer)->getJson('/chat/inbox/admin')->assertForbidden();
    $this->actingAs($this->customer)->postJson('/chat/support', ['subject' => 'x', 'body' => 'y'])->assertForbidden();
    // Admins cannot read customer ↔ seller chats through the widget.
    $this->actingAs($this->admin)->getJson("/chat/conversations/{$customerChat}")->assertNotFound();
});

test('outsiders cannot read or post in a customer chat and uploads are validated', function () {
    $id = startShopChat($this);
    $stranger = User::factory()->customer()->create();

    $this->actingAs($stranger)->getJson("/chat/conversations/{$id}")->assertNotFound();
    $this->actingAs($stranger)->postJson("/chat/conversations/{$id}/messages", ['body' => 'hi'])->assertNotFound();
    $this->actingAs($this->customer)->post("/chat/conversations/{$id}/messages", ['image' => UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertJsonValidationErrors('image');
    $this->actingAs($this->customer)->postJson("/chat/conversations/{$id}/messages", [])->assertJsonValidationErrors('body');
    $this->actingAs($this->seller)->postJson('/chat/shops', ['shop_id' => $this->shop->id])->assertJsonValidationErrors('shop');
});

test('chat history survives signing out and back in', function () {
    $id = startShopChat($this);
    $this->actingAs($this->customer)->postJson("/chat/conversations/{$id}/messages", ['body' => 'Remember me'])->assertCreated();
    $this->post('/logout');

    $this->actingAs($this->customer->fresh())->getJson('/chat/inbox/customer')->assertJsonPath('data.0.last_message.preview', 'Remember me');
});

test('admins get a seller support page and the mobile api serves the same messaging', function () {
    $this->actingAs($this->admin)->get('/admin/support?conversation=5')
        ->assertInertia(fn ($page) => $page->component('Admin/Support/Index')->where('initialConversation', 5));
    $this->actingAs($this->customer)->get('/admin/support')->assertForbidden();

    $this->app['auth']->forgetGuards();
    $token = $this->seller->createToken('seller-app')->plainTextToken;
    $id = $this->withToken($token)->post('/api/v1/messaging/support', ['subject' => 'App help', 'image' => UploadedFile::fake()->image('screen.png')], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $image = $this->withToken($token)->getJson("/api/v1/messaging/conversations/{$id}")->assertOk()->json('data.messages.0.image_url');

    expect($image)->toContain('/api/v1/chats/messages/');
    $this->withToken($token)->get($image)->assertOk();
    $this->withToken($token)->getJson('/api/v1/messaging/summary')->assertOk()->assertJsonPath('inboxes', ['customer', 'shop', 'support']);
});
