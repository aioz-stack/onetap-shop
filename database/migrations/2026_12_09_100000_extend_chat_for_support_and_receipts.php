<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat channels and receipts:
 * - conversations.type now separates `customer_shop` (customer ↔ seller) from `seller_support` (seller ↔ admin team);
 *   support conversations carry a subject and an open/closed status.
 * - customer conversations remember the product or order the chat was last opened from.
 * - participants keep message-id watermarks: the last message delivered to them and the last one they read
 *   (exact, unlike second-precision timestamps), which drive unread counts and ✓/✓✓ receipts.
 * - messages may carry an image attachment, stored on the private disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('subject', 150)->nullable()->after('type');
            $table->string('status', 20)->default('open')->after('subject');
            $table->foreignId('product_id')->nullable()->after('shop_id')->constrained()->nullOnDelete();
            $table->foreignId('seller_order_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
            $table->index(['type', 'shop_id']);
            $table->index(['type', 'status', 'last_message_at']);
        });

        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->unsignedBigInteger('last_read_message_id')->nullable()->after('last_read_at');
            $table->unsignedBigInteger('last_delivered_message_id')->nullable()->after('last_read_message_id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('attachment_mime', 50)->nullable()->after('attachment_path');
            $table->index(['conversation_id', 'id']);
        });

        // Carry existing read state over: everything up to the old read time counts as read and delivered.
        DB::table('conversation_participants')->whereNotNull('last_read_at')->orderBy('id')->each(function ($participant) {
            $lastRead = DB::table('messages')
                ->where('conversation_id', $participant->conversation_id)
                ->where('created_at', '<=', $participant->last_read_at)
                ->max('id');

            if ($lastRead) {
                DB::table('conversation_participants')->where('id', $participant->id)->update([
                    'last_read_message_id' => $lastRead,
                    'last_delivered_message_id' => $lastRead,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'id']);
            $table->dropColumn('attachment_mime');
        });

        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropColumn(['last_read_message_id', 'last_delivered_message_id']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['type', 'shop_id']);
            $table->dropIndex(['type', 'status', 'last_message_at']);
            $table->dropConstrainedForeignId('seller_order_id');
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn(['subject', 'status']);
        });
    }
};
