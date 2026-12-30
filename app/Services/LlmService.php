<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Chat generation from the self-hosted Ollama service.
 *
 * This is the agent's brain: it receives the conversation, decides which
 * tools to call (Ollama tool-calling API), and writes the final reply
 * grounded in tool results. No answer text lives in PHP code.
 */
class LlmService
{
    /**
     * One chat turn. Returns the assistant message array
     * (content + optional tool_calls), or null if Ollama is unavailable.
     *
     * @param  array<int, array>  $messages
     * @param  array<int, array>  $tools
     * @param  null|callable(string): void  $onToken  streamed content tokens
     */
    public function chat(array $messages, array $tools = [], ?callable $onToken = null): ?array
    {
        $payload = [
            'model' => config('chatbot.llm_model'),
            'messages' => $messages,
            'stream' => $onToken !== null,
            'keep_alive' => config('chatbot.llm_keep_alive', '30m'),
            'options' => [
                'temperature' => (float) config('chatbot.llm_temperature', 0.3),
                'num_predict' => (int) config('chatbot.llm_num_predict', 500),
                'num_ctx' => (int) config('chatbot.llm_num_ctx', 8192),
            ],
        ];
        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        try {
            $request = Http::timeout((float) config('chatbot.llm_timeout', 300))
                ->acceptJson();

            if ($onToken === null) {
                $response = $request->post($this->url(), $payload);
                if (! $response->successful()) {
                    Log::warning('chatbot.llm_failed', ['status' => $response->status()]);

                    return null;
                }

                return $response->json('message');
            }

            // Streaming: Ollama sends newline-delimited JSON chunks.
            $response = $request->withOptions(['stream' => true])->post($this->url(), $payload);
            if (! $response->successful()) {
                Log::warning('chatbot.llm_failed', ['status' => $response->status()]);

                return null;
            }

            $content = '';
            $toolCalls = [];
            $buffer = '';
            $body = $response->toPsrResponse()->getBody();
            while (! $body->eof()) {
                $buffer .= $body->read(1024);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '') {
                        continue;
                    }
                    $chunk = json_decode($line, true);
                    $delta = $chunk['message']['content'] ?? '';
                    if ($delta !== '') {
                        $content .= $delta;
                        $onToken($delta);
                    }
                    foreach ($chunk['message']['tool_calls'] ?? [] as $call) {
                        $toolCalls[] = $call;
                    }
                }
            }

            $message = ['role' => 'assistant', 'content' => $content];
            if ($toolCalls !== []) {
                $message['tool_calls'] = $toolCalls;
            }

            return $message;
        } catch (\Throwable $e) {
            Log::warning('chatbot.llm_unavailable', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function url(): string
    {
        return rtrim((string) config('chatbot.ollama_url'), '/').'/api/chat';
    }
}
