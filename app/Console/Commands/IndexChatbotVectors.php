<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\EmbeddingService;
use App\Services\VectorSearchService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Chunk + embed the catalogue into pgvector for semantic chatbot search.
 *
 * Per product: title/category chunk, short-description chunk, description
 * split into ~500-char chunks with overlap, and a features chunk.
 * Re-runnable: each product's chunks are replaced atomically.
 */
class IndexChatbotVectors extends Command
{
    protected $signature = 'chatbot:index {--fresh : Truncate the index before rebuilding}';

    protected $description = 'Embed product chunks into pgvector for semantic chatbot search';

    public function handle(EmbeddingService $embeddings, VectorSearchService $vectors): int
    {
        if (! $vectors->ensureSchema()) {
            $this->error('Vector database unavailable. Check VECTOR_DB_* env vars.');

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $vectors->truncate();
            $this->info('Index truncated.');
        }

        $products = Product::with('category')->orderBy('id')->get();
        $this->info("Indexing {$products->count()} products with ".config('chatbot.embed_model').'…');

        $indexedProducts = 0;
        $indexedChunks = 0;
        $failed = 0;

        foreach ($products->chunk(16) as $batch) {
            // Build chunks for the whole batch, embed in one Ollama call.
            $pending = [];
            $texts = [];
            foreach ($batch as $product) {
                foreach ($this->chunksFor($product) as $chunk) {
                    $pending[] = [$product, $chunk];
                    $texts[] = $chunk['content'];
                }
            }

            $vectorsBatch = $embeddings->embed($texts, timeout: 120);
            if ($vectorsBatch === null) {
                $this->error('Embedding request failed; is Ollama running with the model pulled?');

                return self::FAILURE;
            }

            $byProduct = [];
            foreach ($pending as $i => [$product, $chunk]) {
                $chunk['embedding'] = $vectorsBatch[$i];
                $byProduct[$product->id]['product'] = $product;
                $byProduct[$product->id]['chunks'][] = $chunk;
            }

            foreach ($byProduct as $entry) {
                if ($vectors->replaceProductChunks($entry['product']->id, $entry['product']->slug, $entry['chunks'])) {
                    $indexedProducts++;
                    $indexedChunks += count($entry['chunks']);
                } else {
                    $failed++;
                }
            }

            $this->info("  {$indexedProducts}/{$products->count()} products, {$indexedChunks} chunks");
        }

        $this->info("Done: {$indexedProducts} products, {$indexedChunks} chunks indexed, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<int, array{type: string, content: string}> */
    private function chunksFor(Product $product): array
    {
        $chunks = [];
        $category = $product->category?->name ?? '';

        $chunks[] = [
            'type' => 'title',
            'content' => trim($product->title.($category ? " — {$category}" : '')),
        ];

        $short = $this->clean($product->short_description ?? '');
        if ($short !== '') {
            $chunks[] = ['type' => 'short_description', 'content' => $product->title.'. '.$short];
        }

        $description = $this->clean($product->description ?? '');
        foreach ($this->split(Str::limit($description, 4000, ''), 500, 80) as $piece) {
            $chunks[] = ['type' => 'description', 'content' => $product->title.'. '.$piece];
        }

        $features = $this->featuresText($product);
        if ($features !== '') {
            $chunks[] = ['type' => 'features', 'content' => $product->title.'. '.$features];
        }

        // De-duplicate identical chunk text (imported data repeats itself).
        foreach ($chunks as &$chunk) {
            $chunk['content'] = mb_scrub($chunk['content'], 'UTF-8');
        }
        unset($chunk);

        $seen = [];

        return array_values(array_filter($chunks, function ($chunk) use (&$seen) {
            $key = md5($chunk['content']);
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        }));
    }

    /** Split text into ~$size-char chunks on word boundaries, with overlap. */
    private function split(string $text, int $size, int $overlap): array
    {
        if ($text === '') {
            return [];
        }
        if (strlen($text) <= $size) {
            return [$text];
        }

        $pieces = [];
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length) {
            $slice = substr($text, $offset, $size);
            if ($offset + $size < $length) {
                $lastSpace = strrpos($slice, ' ');
                if ($lastSpace !== false && $lastSpace > $size * 0.6) {
                    $slice = substr($slice, 0, $lastSpace);
                }
            }
            $pieces[] = trim($slice);
            if ($offset + $size >= $length) {
                break;
            }
            $offset += max(1, strlen($slice) - $overlap);
        }

        return array_values(array_filter($pieces));
    }

    private function featuresText(Product $product): string
    {
        $features = is_array($product->features) ? $product->features : [];
        $parts = [];
        foreach ($features as $key => $value) {
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            if (is_string($key) && Str::lower($key) === 'availability') {
                continue;
            }
            $parts[] = is_string($key) ? "{$key}: {$value}" : (string) $value;
        }

        return implode('. ', $parts);
    }

    private function clean(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');

        $text = mb_scrub($text, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $text)));
    }
}
