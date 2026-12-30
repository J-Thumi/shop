<?php

namespace App\Http\Controllers;

use App\Services\ChatbotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatbotController extends Controller
{
    /** Non-streaming JSON turn (API clients, tests). */
    public function message(Request $request, ChatbotService $chatbot): JsonResponse
    {
        $data = $this->validated($request);

        return response()->json($chatbot->answer($data['message'], $data['history'] ?? []));
    }

    /** Server-sent events: status, token…, done (with cards/cart). */
    public function stream(Request $request, ChatbotService $chatbot): StreamedResponse
    {
        $data = $this->validated($request);

        return response()->stream(function () use ($chatbot, $data) {
            $emit = function (string $event, $payload) {
                echo 'event: '.$event."\n";
                echo 'data: '.json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };
            $emit('status', 'Thinking…');
            $result = $chatbot->answer(
                $data['message'],
                $data['history'] ?? [],
                fn (string $event, $payload) => $emit($event, $payload),
            );
            $emit('done', $result);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'history' => ['nullable', 'array', 'max:24'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:2000'],
        ]);
    }
}
