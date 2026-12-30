<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use PDO;

/**
 * pgvector-backed semantic search over product chunks.
 *
 * Lives in its own Postgres database (jostech_shop_vectors) so it never
 * touches the Chungamama database on the same server. Every method fails
 * soft (empty result) so the chatbot keeps working keyword-only.
 */
class VectorSearchService
{
    private ?PDO $pdo = null;

    private bool $unavailable = false;

    public function __construct(private EmbeddingService $embeddings) {}

    public function connection(): ?PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        if ($this->unavailable) {
            return null;
        }

        $db = config('chatbot.vector_db');
        if (empty($db['password'])) {
            $this->unavailable = true;

            return null;
        }

        try {
            $this->pdo = new PDO(
                sprintf('pgsql:host=%s;port=%d;dbname=%s', $db['host'], $db['port'], $db['database']),
                $db['username'],
                $db['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
            );
        } catch (\Throwable $e) {
            Log::warning('chatbot.vector_db_unavailable', ['error' => $e->getMessage()]);
            $this->unavailable = true;

            return null;
        }

        return $this->pdo;
    }

    /** Create extension/table/index if missing. Used by chatbot:index. */
    public function ensureSchema(): bool
    {
        $pdo = $this->connection();
        if (! $pdo) {
            return false;
        }

        $dimensions = (int) config('chatbot.embed_dimensions', 768);
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS vector');
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS product_chunks (
                id BIGSERIAL PRIMARY KEY,
                product_id BIGINT NOT NULL,
                slug TEXT NOT NULL,
                chunk_type TEXT NOT NULL,
                content TEXT NOT NULL,
                embedding vector({$dimensions}) NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS product_chunks_product_idx ON product_chunks (product_id)');
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS product_chunks_embedding_idx '
            .'ON product_chunks USING hnsw (embedding vector_cosine_ops)'
        );
        // Site knowledge (returns/delivery/payment/contact/terms pages)
        // lives beside product chunks so FAQs are answered by retrieval,
        // never by hardcoded answer strings in PHP.
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS knowledge_chunks (
                id BIGSERIAL PRIMARY KEY,
                source TEXT NOT NULL,
                title TEXT NOT NULL,
                url TEXT NOT NULL,
                content TEXT NOT NULL,
                embedding vector({$dimensions}) NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
            )"
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS knowledge_chunks_embedding_idx '
            .'ON knowledge_chunks USING hnsw (embedding vector_cosine_ops)'
        );

        return true;
    }

    /**
     * Replace all chunks for one product (idempotent re-indexing).
     *
     * @param  array<int, array{type: string, content: string, embedding: array<int, float>}>  $chunks
     */
    public function replaceProductChunks(int $productId, string $slug, array $chunks): bool
    {
        $pdo = $this->connection();
        if (! $pdo) {
            return false;
        }

        $pdo->beginTransaction();
        try {
            $delete = $pdo->prepare('DELETE FROM product_chunks WHERE product_id = ?');
            $delete->execute([$productId]);

            $insert = $pdo->prepare(
                'INSERT INTO product_chunks (product_id, slug, chunk_type, content, embedding, updated_at) '
                .'VALUES (?, ?, ?, ?, ?::vector, now())'
            );
            foreach ($chunks as $chunk) {
                $insert->execute([
                    $productId,
                    $slug,
                    $chunk['type'],
                    $chunk['content'],
                    '['.implode(',', $chunk['embedding']).']',
                ]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            Log::warning('chatbot.vector_upsert_failed', ['product_id' => $productId, 'error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    public function truncate(): bool
    {
        $pdo = $this->connection();
        if (! $pdo) {
            return false;
        }
        $pdo->exec('TRUNCATE product_chunks');

        return true;
    }

    /**
     * Semantic search: best chunk similarity per product.
     *
     * @return array<int, float> product_id => cosine similarity (0..1)
     */
    public function search(string $query, int $limit = 12): array
    {
        $pdo = $this->connection();
        if (! $pdo) {
            return [];
        }

        $embedding = $this->embeddings->embedOne($query);
        if (! $embedding) {
            return [];
        }

        try {
            $statement = $pdo->prepare(
                'SELECT product_id, MAX(1 - (embedding <=> ?::vector)) AS similarity '
                .'FROM product_chunks GROUP BY product_id ORDER BY similarity DESC LIMIT ?'
            );
            $statement->bindValue(1, '['.implode(',', $embedding).']');
            $statement->bindValue(2, $limit, PDO::PARAM_INT);
            $statement->execute();

            $results = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $results[(int) $row['product_id']] = (float) $row['similarity'];
            }

            return $results;
        } catch (\Throwable $e) {
            Log::warning('chatbot.vector_search_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** Replace all knowledge chunks for one source page. */
    public function replaceKnowledgeChunks(string $source, string $title, string $url, array $chunks): bool
    {
        $pdo = $this->connection();
        if (! $pdo) {
            return false;
        }
        $pdo->beginTransaction();
        try {
            $delete = $pdo->prepare('DELETE FROM knowledge_chunks WHERE source = ?');
            $delete->execute([$source]);
            $insert = $pdo->prepare(
                'INSERT INTO knowledge_chunks (source, title, url, content, embedding, updated_at) '
                .'VALUES (?, ?, ?, ?, ?::vector, now())'
            );
            foreach ($chunks as $chunk) {
                $insert->execute([$source, $title, $url, $chunk['content'], '['.implode(',', $chunk['embedding']).']']);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            Log::warning('chatbot.knowledge_upsert_failed', ['source' => $source, 'error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * Semantic search over site-knowledge chunks.
     *
     * @return array<int, array{title: string, url: string, content: string, similarity: float}>
     */
    public function searchKnowledge(string $query, int $limit = 4): array
    {
        $pdo = $this->connection();
        if (! $pdo) {
            return [];
        }
        $embedding = $this->embeddings->embedOne($query);
        if (! $embedding) {
            return [];
        }
        try {
            $statement = $pdo->prepare(
                'SELECT title, url, content, 1 - (embedding <=> ?::vector) AS similarity '
                .'FROM knowledge_chunks ORDER BY embedding <=> ?::vector LIMIT ?'
            );
            $vector = '['.implode(',', $embedding).']';
            $statement->bindValue(1, $vector);
            $statement->bindValue(2, $vector);
            $statement->bindValue(3, $limit, PDO::PARAM_INT);
            $statement->execute();

            return array_map(fn ($row) => [
                'title' => $row['title'],
                'url' => $row['url'],
                'content' => $row['content'],
                'similarity' => (float) $row['similarity'],
            ], $statement->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable $e) {
            Log::warning('chatbot.knowledge_search_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
