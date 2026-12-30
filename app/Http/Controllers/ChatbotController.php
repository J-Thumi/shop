<?php

namespace App\Http\Controllers;

use App\Services\ChatbotService;
use App\Services\ChatHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatbotController extends Controller
{
    public function __construct(private ChatHistoryService $history) {}

    /** Latest 20 messages; older pages via ?before_id= (scroll-up). */
    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $conversation = $this->history->conversation($request);
        $page = $this->history->page(
            $conversation,
            $validated['before_id'] ?? null,
            $validated['limit'] ?? 20
        );

        return response()->json([
            'messages' => $page['messages']->map(fn ($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => $m->content,
                'products' => $m->meta['products'] ?? [],
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'has_more' => $page['has_more'],
            'next_cursor' => $page['next_cursor'],
        ]);
    }

    /** Non-streaming JSON turn (API clients, tests). */
    public function message(Request $request, ChatbotService $chatbot): JsonResponse
    {
        $data = $this->validated($request);
        $conversation = $this->history->conversation($request);
        $history = $this->history->recentHistory($conversation, (int) config('chatbot.agent_history_turns', 10));
        $this->history->record($conversation, 'user', $data['message']);

        $result = $chatbot->answer($data['message'], $history);
        $this->history->record($conversation, 'assistant', $result['reply'], [
            'products' => $result['products'], 'cart' => $result['cart'],
        ]);

        return response()->json($result);
    }

    /** Server-sent events: status, token…, done (with cards/cart). */
    public function stream(Request $request, ChatbotService $chatbot): StreamedResponse
    {
        $data = $this->validated($request);
        $conversation = $this->history->conversation($request);
        $history = $this->history->recentHistory($conversation, (int) config('chatbot.agent_history_turns', 10));
        $this->history->record($conversation, 'user', $data['message']);

        return response()->stream(function () use ($chatbot, $data, $conversation, $history) {
            $emit = function (string $event, $payload) {
                echo 'event: '.$event."\n";
                echo 'data: '.json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };
            $emit('status', 'Understanding your question');
            $result = $chatbot->answer(
                $data['message'],
                $history,
                fn (string $event, $payload) => $emit($event, $payload),
            );
            $this->history->record($conversation, 'assistant', $result['reply'], [
                'products' => $result['products'], 'cart' => $result['cart'],
            ]);
            $emit('done', $result);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function validated(Request $request): array
    {
        // History is server-side now; any client-sent history is ignored.
        return $request->validate([
            'message' => ['required', 'string', 'max:500'],
        ]);
    }
}
