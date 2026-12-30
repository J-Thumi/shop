<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Embeddings from the self-hosted Ollama service (free, no API keys).
 * Returns null on any failure so callers can degrade gracefully.
 */
class EmbeddingService
{
    /**
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>>|null
     */
    public function embed(array $texts, ?float $timeout = null): ?array
    {
        if ($texts === []) {
            return [];
        }

        try {
            $response = Http::timeout($timeout ?? (float) config('chatbot.embed_timeout', 3))
                ->acceptJson()
                ->post(rtrim((string) config('chatbot.ollama_url'), '/').'/api/embed', [
                    'model' => config('chatbot.embed_model'),
                    'input' => array_map(fn ($t) => mb_scrub($t, 'UTF-8'), array_values($texts)),
                ]);

            if (! $response->successful()) {
                Log::warning('chatbot.embed_failed', ['status' => $response->status()]);

                return null;
            }

            $embeddings = $response->json('embeddings');
            if (! is_array($embeddings) || count($embeddings) !== count($texts)) {
                return null;
            }

            return $embeddings;
        } catch (\Throwable $e) {
            Log::warning('chatbot.embed_unavailable', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array<int, float>|null */
    public function embedOne(string $text, ?float $timeout = null): ?array
    {
        $result = $this->embed([$text], $timeout);

        return $result[0] ?? null;
    }
}
