# Jostech Assistant — floating chatbot

A floating chat widget on every storefront page that answers product, price,
delivery, payment and returns questions from the live catalogue. It uses
deterministic retrieval logic plus free, self-hosted semantic search
(Ollama embeddings + pgvector — no paid APIs, no per-message cost), so prices
and availability text always match the database. Teaching-style deep dive:
[chatbot-nlp-vector-search.md](chatbot-nlp-vector-search.md).

## Architecture

```
Browser widget (Blade partial, vanilla JS)
        │  POST /chatbot/message   { message, context }
        ▼
ChatbotController  ── validation (message ≤ 500 chars, context shape)
        ▼
ChatbotService::answer()
        ├── FAQ intents (delivery / returns / payment / contact / orders)
        ├── Category resolution (name, slug, distinctive word)
        ├── Budget parsing ("under 10000", "below 5k")
        ├── Ranked product search over the products table
        ├── Semantic search (Ollama nomic-embed-text → pgvector chunks)
        │     merged hybrid-style with keyword scores
        └── Human handoff (contact page + WhatsApp from config)
        ▼
JSON { reply, products[], suggestions[], context{} }
```

## Files changed

| File | Purpose |
|---|---|
| `app/Services/ChatbotService.php` | All answering logic: intents, category resolution, budget parsing, ranked search, product-card shaping |
| `app/Http/Controllers/ChatbotController.php` | Thin controller: validates input, returns JSON |
| `resources/views/partials/chatbot.blade.php` | Floating button + chat panel + vanilla JS (fetch, chips, product cards) |
| `resources/views/layouts/app.blade.php` | One line: `@include('partials.chatbot')` before `@stack('scripts')` |
| `routes/web.php` | `POST /chatbot/message` named `chatbot.message`, throttled |
| `docs/chatbot.md` | This document |
| `app/Services/EmbeddingService.php` | Ollama `/api/embed` client (fails soft) |
| `app/Services/VectorSearchService.php` | pgvector schema/upsert/cosine search (fails soft) |
| `app/Console/Commands/IndexChatbotVectors.php` | `chatbot:index` chunk+embed pipeline |
| `config/chatbot.php` | Ollama/vector env config |
| `docker-compose.yml` | Local stack incl. Ollama model auto-pull |
| `docs/chatbot-nlp-vector-search.md` | Teaching-style NLP/vector deep dive |

## Endpoint contract

`POST /chatbot/message` — same-origin, CSRF-protected (widget sends the
`X-CSRF-TOKEN` header from the page), `Accept: application/json`.

Request:

```json
{
  "message": "CCTV camera under 10000",
  "context": { "category": "aluminium-fiberglass-ladders", "product": null }
}
```

`message` is required, string, max 500 characters. `context` is optional and
echoes back whatever the previous response returned, so follow-ups like
"under 6000" keep the last category.

Response:

```json
{
  "reply": "Here is what fits your budget of KSh 10,000:",
  "products": [
    {
      "title": "Hikvision Bullet Camera 2MP",
      "price": 1800.0,
      "price_formatted": "KSh 1,800.00",
      "regular_price_formatted": null,
      "image": "https://shop.jostech.co.ke/storage/products/…",
      "url": "https://shop.jostech.co.ke/products/…",
      "category": "CCTV Cameras and Accessories"
    }
  ],
  "suggestions": ["Delivery", "Payment", "Returns"],
  "context": { "category": "cctv-cameras-and-accessories", "product": "…" }
}
```

Up to 4 product cards per answer. `price` is the sale price when one is set,
otherwise the regular price. `regular_price_formatted` is only present for
on-sale items (rendered struck through).

## Intent and logic rules (in priority order)

1. **Human handoff** — "human", "agent", "whatsapp", "contact", "phone
   number" → contact page link plus WhatsApp link built from
   `config('services.whatsapp.number')` (env `WHATSAPP_PHONE_NUMBER_ID`).
   No number is hard-coded in the chatbot.
2. **Product detail** — "more info", "details", "tell me about", "specs",
   "features of", "describe" + a product reference returns rich text detail
   (title, price/sale saving, availability, category, brand, SKU, cleaned
   short + long description, key features, product link) plus the product
   card. Price/currency/category noise in a pasted card line
   ("… KSh 1,500.00 Cctv") is stripped before matching, and a bare
   "more info" follow-up uses the last shown product from context.
3. **Greeting / thanks** — English and Swahili greetings (`habari`, `jambo`,
   `sasa`, `asante`).
3. **Returns & warranty** — mirrors `/returns`: 7-day unused returns, 48-hour
   reporting for faulty/damaged/wrong items, refunds in 3–5 business days.
4. **Delivery / pickup** — orders are collected from a pickup location chosen
   at checkout; delivery areas, timelines and charges are confirmed at
   checkout or by the team. No delivery fee is invented.
5. **Payment** — pay at the selected pickup location when collecting; no
   advance payment is taken on the website (matches checkout behaviour).
6. **Location / hours** — Kenya-wide, collection via pickup locations; points
   to `/contact` rather than inventing an address or hours.
7. **Order tracking** — account Orders page + confirmation tracking details.
8. **Prices chip** — bare "prices"/"catalogue" prompts for a product name.
9. **Cheapest / most expensive** — optionally scoped to a resolved category
   or the context category; sorted by effective price.
10. **Category browsing** — a resolved category with few other tokens returns
    4 entry options plus a link to the full filtered listing
    (`/?category=<slug>`).
11. **Product search** — everything else, with optional budget filter.
12. **Budget miss** — if nothing in the category fits the budget, the cheapest
    item in that category is offered instead.
13. **Fallback** — suggests example phrasings and browsing, with chips.

## Product search ranking

- The message is tokenised; stop words ("price", "show", "want", …) and
  amounts ≥ 1000 (budgets) are dropped. Small numbers are kept, so
  "6 step ladder" matches the 6-step products first.
- Candidate query: `LIKE` match on title, short description, features JSON,
  or category name; optional `category_id` scope; optional budget filter
  `COALESCE(sale_price, regular_price) <= budget`. At most 150 candidates.
- Scoring per token: title +10, category name +6, features +3, short
  description +2, plural-stem title hit ("ladders" → "ladder") +8, exact
  standalone number in title +15. Zero-score candidates are dropped.
- Budget parsing accepts `under|below|less than|max|budget` followed by an
  amount, with commas and a `k` suffix (`under 5k` = 5,000).

Category resolution normalises case, punctuation and `&`/`and`, then matches
the longest of: full category name, slug words, or a single distinctive word
(length ≥ 4, excluding generic words like "products"/"accessories") — so
"ladders" and "cctv" resolve on their own.

## FAQ sources of truth

Answers must stay in sync with these pages; update the service when they change:

- Returns wording → `resources/views/legal/returns.blade.php` (`/returns`)
- Delivery/collection wording → terms page §7 and checkout pickup flow
- Payment wording → `resources/views/checkout/index.blade.php`
  ("pay at the selected pickup location")
- WhatsApp number → `config/services.php` (`WHATSAPP_PHONE_NUMBER_ID` env)

## UI widget

- Floating pill button bottom-right ("Ask us", chat icon), `z-60`, opens a
  panel (max `min(92vw, 24rem)` wide, `min(75vh, 34rem)` tall) so it is
  mobile-safe and does not cover checkout actions on small screens.
- Header "Jostech Assistant", message list (`aria-live="polite"`), quick-reply
  chips (Prices, Delivery, Returns, Payment, Talk to human), input + Send.
- Accessibility: `aria-label`/`aria-expanded`/`aria-controls` on the toggle,
  `role="dialog"`, labelled input, Escape closes, focus moves to the input on
  open and back to the toggle on close.
- All user and server text is HTML-escaped before insertion; URLs in replies
  are linkified after escaping. Product cards link to the product page.
- No dependencies: Tailwind classes already in the layout plus vanilla JS.

## Semantic search (NLP/vector) operations

- Model: `nomic-embed-text` (768 dims) in the server's Ollama service;
  vectors in dedicated `shopvectors` service (`pgvector/pgvector:pg14`,
  database `jostech_shop_vectors`, HNSW cosine index). The main Postgres
  image lacks pgvector binaries, hence the separate service — Chungamama's
  database is never touched.
- Index/reindex: `php artisan chatbot:index` (add `--fresh` to rebuild).
  Per product: title, short-description, ~500-char description (80 overlap)
  and features chunks. Re-runnable; each product's chunks replace atomically.
- Hybrid merge: keyword hit `0.7×normalised keyword + 0.3×similarity`;
  vector-only hit `0.85×similarity`, minimum similarity 0.45.
- Failure mode: Ollama/pgvector down or slow (>3s embed timeout) → silent
  keyword-only fallback; chat never errors.
- Local dev: `docker compose up --build` (Ollama model auto-pulled), then
  `docker compose exec app php artisan chatbot:index`.

## Config and environment

Chatbot/vector env vars (see `config/chatbot.php`): `OLLAMA_URL`,
`EMBED_MODEL`, `EMBED_DIMENSIONS`, `EMBED_TIMEOUT`, `VECTOR_DB_HOST`,
`VECTOR_DB_PORT`, `VECTOR_DB_DATABASE`, `VECTOR_DB_USERNAME`,
`VECTOR_DB_PASSWORD`, `VECTOR_MIN_SIMILARITY`. Also reads:

- `WHATSAPP_PHONE_NUMBER_ID` — WhatsApp handoff number (via
  `config/services.php`); if empty, handoff shows the contact page only.
- `APP_URL` — used to build absolute category/product links.

## Throttling and security

- Route throttle: **30 requests/minute/IP** (`throttle:30,1`).
- CSRF token required (standard web middleware); input validated
  (`message` ≤ 500 chars, context fields length-capped).
- Read-only: the endpoint never writes to the database and exposes only
  public catalogue fields (title, price, image, URL, category).
- Output is JSON; the widget escapes everything before rendering, so a
  message containing markup cannot inject HTML.

## Deployment

Production runs a layered image on the Contabo CapRover `shop` app:

```sh
# on the server, in /root/shop-build (patched clone)
docker build -f /tmp/Dockerfile.chatbot -t shop-local:chatbot-20261230 .
docker service update --force --image shop-local:chatbot-20261230 shop
```

`Dockerfile.chatbot` layers the five changed files over the previous image
(`shop-local:filter-20261230`). A full rebuild from this repo also works —
the feature is plain Laravel code with no build step. **File permissions:**
copied files must be world-readable (`chmod 644`); root-owned `640` files
cause php-fpm 500s (this bit the first deploy and was fixed).

Backups from the first deploy: `/root/shop-chatbot-backup-20261230/`
(original `routes/web.php` and layout, build/update logs, chmod 700).

## Testing samples (verified live, 2026-12-30)

| Question | Result |
|---|---|
| `price of 6 step fiberglass ladder` | 6-step ladders first: KSh 21,500 / KSh 26,600 |
| `CCTV camera under 10000` | 4 cameras ≤ KSh 10,000 (from KSh 1,800) |
| `show me ladders` → `under 6000` | Category options, then 2 ladders ≤ KSh 6,000 (context kept) |
| `cheapest ladder` | From KSh 5,100 |
| `delivery` / `returns` / `how do I pay` | Policy answers matching site pages |
| `talk to human` | Contact page + WhatsApp link from config |
| `Prices` chip | Prompts for a product name with examples |
| `More info on CCTV Power Supply Unit 12V 10 Amps KSh 1,500.00 Cctv` | Rich text detail for that product (price, availability, category, description, features, link) + card |
| `more info` (after a search) | Detail for the last shown product from context |
| gibberish / `<script>…` | Safe fallback / treated as plain text, no injection |

Homepage contains the widget; product, returns and Chungamama pages verified
200 after deploy.

## Rollback

```sh
docker service update --force --image shop-local:rollback-chatbot-20261230 shop
```

(`rollback-chatbot-20261230` is the pre-chatbot `filter-20261230` image.)
In git, revert the two `feat(chatbot)` commits; no migrations are involved.

## Future upgrades

- **LLM answers**: plug a provider (hosted API or the server's Ollama) into
  `ChatbotService::answer()` for free-form questions, keeping the retrieval
  results as grounding context so prices stay exact. Needs an API key or
  model capacity decision from the owner.
- **WhatsApp handoff**: already wired from config; confirm the number is the
  shop's public line, or set `WHATSAPP_PHONE_NUMBER_ID` to change it.
- **Order-aware answers**: authenticated order lookup by order number.
- **Analytics**: log unanswered questions to find catalogue/FAQ gaps.
- **Synonyms**: extend token handling with a small synonym map
  (e.g. "cam" → "camera", "fence" → "electric fence energizer").
