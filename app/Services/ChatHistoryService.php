<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Persistent chat history for guests and logged-in customers.
 *
 * Guests get a long-lived, unguessable cookie token (only its SHA-256
 * hash is stored). When a guest logs in, their conversation is merged
 * into their account, so history follows them across devices. History
 * loads WhatsApp-style: latest 20 messages, older pages on scroll-up.
 */
class ChatHistoryService
{
    public const COOKIE = 'jostech_chat_guest';

    public function conversation(Request $request): ChatConversation
    {
        $guest = $this->guestConversation($request);
        $user = Auth::user();

        if (! $user) {
            return $guest;
        }

        $owned = ChatConversation::where('user_id', $user->id)
            ->orderByDesc('last_message_at')->first();

        if (! $owned) {
            // First login with this browser: adopt the guest history.
            $guest->update(['user_id' => $user->id]);

            return $guest;
        }

        if ($owned->id !== $guest->id && $guest->user_id === null) {
            // Merge guest messages into the account conversation.
            ChatMessage::where('chat_conversation_id', $guest->id)
                ->update(['chat_conversation_id' => $owned->id]);
            $owned->update(['last_message_at' => max($owned->last_message_at, $guest->last_message_at)]);
            $guest->delete();
        }

        return $owned;
    }

    private function guestConversation(Request $request): ChatConversation
    {
        $token = (string) $request->cookie(self::COOKIE, '');
        if ($token !== '') {
            $existing = ChatConversation::where('guest_token_hash', hash('sha256', $token))->first();
            if ($existing) {
                return $existing;
            }
        }

        $token = Str::random(64);
        $conversation = ChatConversation::create([
            'guest_token_hash' => hash('sha256', $token),
            'last_message_at' => now(),
        ]);
        Cookie::queue(Cookie::make(
            self::COOKIE,
            $token,
            60 * 24 * 365, // one year
            '/',
            null,
            $request->secure(),
            true, // httpOnly: widget never reads it
            false,
            'lax'
        ));

        return $conversation;
    }

    public function record(ChatConversation $conversation, string $role, string $content, ?array $meta = null): ChatMessage
    {
        $message = $conversation->messages()->create([
            'role' => $role,
            'content' => $content,
            'meta' => $meta,
        ]);
        $conversation->update(['last_message_at' => now()]);

        return $message;
    }

    /** Latest turns for agent context, oldest first. */
    public function recentHistory(ChatConversation $conversation, int $turns = 10): array
    {
        return $conversation->messages()->orderByDesc('id')->limit($turns * 2)->get()
            ->reverse()->map(fn (ChatMessage $m) => [
                'role' => $m->role, 'content' => $m->content,
            ])->values()->all();
    }

    /**
     * One page of history, WhatsApp-style: newest page first call,
     * then older pages via before_id cursor.
     *
     * @return array{messages: Collection, has_more: bool, next_cursor: ?int}
     */
    public function page(ChatConversation $conversation, ?int $beforeId, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $query = $conversation->messages()->orderByDesc('id');
        if ($beforeId) {
            $query->where('id', '<', $beforeId);
        }
        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit)->reverse()->values();

        return [
            'messages' => $page,
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? $page->first()?->id : null,
        ];
    }
}
