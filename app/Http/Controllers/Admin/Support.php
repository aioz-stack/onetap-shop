<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Seller support inbox: the full-page view of the admin team's seller ↔ admin chats.
 * The page loads conversations itself from the chat endpoints (/chat/inbox/admin).
 */
class Support extends Controller
{
    public function index(Request $request): Response
    {
        $request->validate(['conversation' => ['nullable', 'integer']]);

        return Inertia::render('Admin/Support/Index', [
            'initialConversation' => $request->integer('conversation') ?: null,
        ]);
    }
}
