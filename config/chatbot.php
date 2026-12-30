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

    /*
    | The agent brain: a local Ollama instruct model with tool calling.
    | qwen2.5:3b and llama3.2 both support tools; qwen2.5:3b follows
    | tool schemas and grounding instructions more reliably at a similar
    | size, so it is the default. Swap with LLM_MODEL, no code change.
    */
    'llm_model' => env('LLM_MODEL', 'qwen2.5:3b'),
    'llm_timeout' => (float) env('LLM_TIMEOUT', 300),
    'llm_temperature' => (float) env('LLM_TEMPERATURE', 0.3),
    'llm_num_predict' => (int) env('LLM_NUM_PREDICT', 500),
    'llm_num_ctx' => (int) env('LLM_NUM_CTX', 8192),
    'llm_keep_alive' => env('LLM_KEEP_ALIVE', '30m'),

    // Agent loop guardrails (infrastructure, not answers).
    'agent_max_steps' => (int) env('AGENT_MAX_STEPS', 6),
    'agent_history_turns' => (int) env('AGENT_HISTORY_TURNS', 10),

    // Persistent history: guests identified by a 1-year cookie token
    // (hash stored), merged into the account on login. Messages older
    // than this many days may be pruned (0 = keep forever).
    'history_page_size' => (int) env('CHAT_HISTORY_PAGE_SIZE', 20),
    'history_retention_days' => (int) env('CHAT_HISTORY_RETENTION_DAYS', 730),
];
