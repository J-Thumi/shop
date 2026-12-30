<?php

return [
    /*
    | Free, self-hosted NLP/vector search for the chatbot.
    | Embeddings come from the shop's own Ollama service; vectors live in a
    | dedicated pgvector database. If either is unreachable the chatbot
    | silently falls back to keyword-only search.
    */
    'ollama_url' => env('OLLAMA_URL', 'http://ollama:11434'),
    'embed_model' => env('EMBED_MODEL', 'nomic-embed-text'),
    'embed_dimensions' => (int) env('EMBED_DIMENSIONS', 768),
    'embed_timeout' => (float) env('EMBED_TIMEOUT', 3),

    'vector_db' => [
        'host' => env('VECTOR_DB_HOST', 'postgresql'),
        'port' => (int) env('VECTOR_DB_PORT', 5432),
        'database' => env('VECTOR_DB_DATABASE', 'jostech_shop_vectors'),
        'username' => env('VECTOR_DB_USERNAME', 'jostech_shop_vectors'),
        'password' => env('VECTOR_DB_PASSWORD', ''),
    ],

    // Minimum cosine similarity for a vector-only product to be shown.
    'vector_min_similarity' => (float) env('VECTOR_MIN_SIMILARITY', 0.45),
];
