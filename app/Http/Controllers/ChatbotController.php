<?php

namespace App\Http\Controllers;

use App\Services\ChatbotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatbotController extends Controller
{
    public function message(Request $request, ChatbotService $chatbot): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'context' => ['nullable', 'array'],
            'context.category' => ['nullable', 'string', 'max:120'],
            'context.product' => ['nullable', 'string', 'max:180'],
        ]);

        return response()->json(
            $chatbot->answer($validated['message'], $validated['context'] ?? [])
        );
    }
}
