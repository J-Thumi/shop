<?php

namespace App\Http\Controllers;

use App\Services\ChatbotService;
use App\Services\ChatHistoryService;
use App\Services\HandoffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatbotController extends Controller
{
    public function __construct(private ChatHistoryService $history, private HandoffService $handoff) {}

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
                'kind' => $m->kind ?? 'message',
                'agent_name' => $m->supportAgent?->display_name,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'has_more' => $page['has_more'],
            'next_cursor' => $page['next_cursor'],
        ] + $this->handoff->statePayload($conversation));
    }

    /** Customer taps "Talk to human": alert agents, AI steps back. */
    public function human(Request $request): JsonResponse
    {
        $conversation = $this->history->conversation($request);
        $payload = $this->handoff->requestHuman($conversation);
        $latest = $conversation->messages()->orderByDesc('id')->first();

        return response()->json($payload + ['last_message_id' => $latest?->id]);
    }

    /** Poll for human replies / state changes while chat is open. */
    public function poll(Request $request): JsonResponse
    {
        $validated = $request->validate(['after_id' => ['nullable', 'integer', 'min:0']]);
        $conversation = $this->history->conversation($request);
        $messages = $conversation->messages()
            ->where('id', '>', $validated['after_id'] ?? 0)
            ->orderBy('id')->limit(50)->get();

        return response()->json([
            'messages' => $messages->map(fn ($m) => [
                'id' => $m->id, 'role' => $m->role, 'content' => $m->content,
                'kind' => $m->kind ?? 'message',
                'agent_name' => $m->supportAgent?->display_name,
                'products' => $m->meta['products'] ?? [],
            ])->values(),
        ] + $this->handoff->statePayload($conversation));
    }

    /** Non-streaming JSON turn (API clients, tests). */
    public function message(Request $request, ChatbotService $chatbot): JsonResponse
    {
        $data = $this->validated($request);
        $conversation = $this->history->conversation($request);
        $history = $this->history->recentHistory($conversation, (int) config('chatbot.agent_history_turns', 10));
        $this->history->record($conversation, 'user', $data['message']);

        if (in_array($conversation->state, ['waiting_human', 'human'], true)) {
            return response()->json([
                'reply' => '', 'products' => [], 'cart' => [],
            ] + $this->handoff->statePayload($conversation));
        }
        if ($conversation->state === 'resolved') {
            $conversation->update(['state' => 'ai']);
        }
        $result = $chatbot->answer($data['message'], $history, null, $conversation);
        $this->history->record($conversation, 'assistant', $result['reply'], [
            'products' => $result['products'], 'cart' => $result['cart'],
        ]);

        return response()->json($result + $this->handoff->statePayload($conversation->fresh()));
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
            if (in_array($conversation->state, ['waiting_human', 'human'], true)) {
                $emit('done', ['reply' => '', 'products' => [], 'cart' => []]
                    + $this->handoff->statePayload($conversation));

                return;
            }
            if ($conversation->state === 'resolved') {
                $conversation->update(['state' => 'ai']);
            }
            $emit('status', 'Understanding your question');
            $result = $chatbot->answer(
                $data['message'],
                $history,
                fn (string $event, $payload) => $emit($event, $payload),
                $conversation,
            );
            $result += $this->handoff->statePayload($conversation->fresh());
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
