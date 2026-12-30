# Jostech Assistant — AI agent (RAG + tools)

A floating agent on every storefront page. It is **not** a hardcoded
chatbot: a self-hosted LLM (Ollama, `qwen2.5:3b` by default) understands
the customer, calls tools, and writes every reply grounded in tool
results. It can search and explain products, answer policy questions
from retrieved site knowledge, manage a cart, place an order
(pay-on-collection) and check order status — like a human support agent.
No paid APIs; everything runs on the shop's own server.

Teaching-style, step-by-step build guide:
[chatbot-nlp-vector-search.md](chatbot-nlp-vector-search.md).

## Architecture

```
Browser widget (Blade + vanilla JS, SSE streaming, history)
        │  POST /chatbot/stream   { message, history[] }
        ▼
ChatbotController ── validation, throttle 20/min/IP, SSE events
        ▼
ChatbotService ── agent loop (max AGENT_MAX_STEPS tool rounds)
        │  system prompt: grounding rules, style, ordering rules
        ▼
LlmService ── Ollama /api/chat, tool calling, token streaming
        │  model decides tool calls
        ▼
AgentTools ── server executes, results fed back to the model
        ├── search_products     hybrid keyword + pgvector semantic
        ├── get_product_details catalogue DB
        ├── list_categories     catalogue DB
        ├── shop_info           RAG over knowledge_chunks (site pages)
        ├── list_pickup_locations
        ├── add/view/remove cart  Laravel session cart
        ├── prepare_order       summary + confirmation gate
        ├── create_order        existing CheckoutService, DB prices
        └── get_order_status    order number + phone/email match
        ▼
SSE: status → token… → done { reply, products[], cart }
```

## Files

| File | Purpose |
|---|---|
| `app/Services/ChatbotService.php` | Agent loop + system prompt (no canned answers) |
| `app/Services/LlmService.php` | Ollama chat client, tool calling, streaming |
| `app/Services/AgentTools.php` | Tool schemas + execution + safety gates |
| `app/Services/EmbeddingService.php` | Ollama `/api/embed` client |
| `app/Services/VectorSearchService.php` | pgvector product + knowledge chunks |
| `app/Console/Commands/IndexChatbotVectors.php` | `chatbot:index` chunk+embed pipeline (products + site pages) |
| `app/Http/Controllers/ChatbotController.php` | JSON + SSE endpoints |
| `resources/views/partials/chatbot.blade.php` | Floating widget, streaming renderer |
| `config/chatbot.php` | Model/agent/vector env config |

## Endpoints

- `POST /chatbot/stream` — SSE `status`, `token`, `done` events (widget).
- `POST /chatbot/message` — same turn as one JSON response (tests/API).
- `GET /chatbot/history?limit=20&before_id=` — persistent history page.

Request: `{ "message": "…" }` (≤ 500 chars). History is server-side:
guests are identified by a 1-year httpOnly cookie token (SHA-256 hash
stored), merged into the account on login, loaded WhatsApp-style
(latest 20, older pages on scroll-up). CSRF-protected, throttled.
Retention: `CHAT_HISTORY_RETENTION_DAYS` + `php artisan chat:prune`.

Replies explain in prose with markdown `[label](url)` links woven into
sentences; product cards supplement the text. The widget escapes the
reply first, then converts only allowlisted links (shop domain, relative
paths, WhatsApp) to anchors — model output cannot inject HTML/URLs.

## Safety (enforced in server code, not trusted to the model)

- Prices/stock re-read from DB at order time; LLM prices never trusted.
- `create_order` requires a prior `prepare_order` summary for the exact
  cart **and** an explicit confirmation in the customer's latest message.
- Order status requires order number + matching phone or email.
- Cart is session-scoped; guest orders reuse the validated
  `CheckoutService` via an email-keyed account. Pay-on-collection only;
  no payment details are ever collected in chat.
- Grounding prompt: facts only from tool results; if retrieval is empty,
  say so and offer a human instead of inventing.

## Config (see .env.example)

`LLM_MODEL` (default `qwen2.5:3b`), `LLM_TIMEOUT`, `LLM_TEMPERATURE`,
`LLM_NUM_PREDICT`, `LLM_NUM_CTX`, `LLM_KEEP_ALIVE`, `AGENT_MAX_STEPS`,
`AGENT_HISTORY_TURNS`, plus `OLLAMA_URL`, `EMBED_MODEL`, `VECTOR_DB_*`.

## Operations

- Re-index after catalogue/page changes: `php artisan chatbot:index`
- Local run: `docker compose up --build` (pulls embed + LLM models),
  then `php artisan chatbot:index` inside the app container.
- Latency on CPU is tens of seconds per turn; the widget streams status
  ("Searching the catalogue…") and tokens so it feels alive. Warm model
  (`LLM_KEEP_ALIVE`) avoids reload cost.
- If Ollama is down the agent returns an infrastructure fallback message
  pointing to the contact page; the shop itself is unaffected.

## Human takeover + admin dashboard

- Customers tap **Talk to human** (or the AI calls `request_human`):
  conversation state `ai → waiting_human → human → ai/resolved`,
  stored on `chat_conversations` with `assigned_agent_id`.
- Support agents are DB rows (`support_agents`: display name, title,
  availability, last seen) linked to user accounts; Josphat is seeded
  from the admin user. The widget header always shows who the customer
  is texting — "Jostech Assistant (AI)" or "Josphat • Support" with
  initials and online dot — and agent replies carry the agent's name.
- Alerts: Filament database notification (sent synchronously, no queue
  worker needed), email to available agents, red waiting badge in the
  dashboard. AI stops answering while a human is assigned; the widget
  polls `/chatbot/poll` every 4s for agent replies.
- **Admin panel:** Filament at `/admin` — Support Chats inbox (thread,
  reply, take over, return to AI, resolve), Support Agents CRUD,
  read-only Products/Orders. Access: `role=admin` or registered agent.
  Login: the shop admin email; password is in
  `/root/shop-admin-credentials.txt` on the server (owner-only).
