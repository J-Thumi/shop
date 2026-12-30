# How I taught the Jostech chatbot to understand meaning — NLP, chunking, embeddings and pgvector

This is the story of how I upgraded the Jostech Assistant from keyword matching
to semantic (meaning-based) search, written the way I would teach it to
someone sitting next to me. I did this because customers do not always type
product names. They type problems: *"something to power my cameras"*, *"climb
to clean gutters"*, *"keep thieves out of my compound"*. My old chatbot only
matched words, so a question with no overlapping words found nothing. I wanted
it to understand **meaning**, and I wanted it to cost **nothing** — no paid
APIs, everything running on my own server.

Before doing anything, ensure you understand the four building blocks. Then
the implementation is just plumbing between them.

---

## 1. The concepts first (what I had to learn before writing code)

### 1.1 NLP and embeddings

NLP (natural language processing) is the umbrella term for making computers
work with human language. The specific tool I used is called an **embedding**.

An embedding model reads a piece of text and outputs a list of numbers — a
**vector**. For the model I chose, that list has **768 numbers**. The magic is
in how the model is trained: texts with similar *meaning* end up with vectors
that point in similar *directions*, even if they share no words.

- "CCTV power supply unit" and "something to power my cameras" → vectors close together.
- "CCTV power supply unit" and "aluminium ladder" → vectors far apart.

So instead of asking *"do these texts share words?"* (keyword search), I ask
*"how close are these vectors?"* (semantic search). That one change is the
whole upgrade.

**Before doing so, ensure** you pick an embedding model, not a chat model.
`llama3.2` *generates* text; it is not built to embed. I used
**`nomic-embed-text`** because:

- it is small (~274 MB) and fast on CPU — my server has no GPU;
- it produces 768-dimension vectors, a good size/quality balance;
- it runs in **Ollama**, which I already had on the server for Chungamama,
  so there was no new service to pay for or maintain;
- Ollama exposes it over plain HTTP (`POST /api/embed`), so PHP can call it
  with no SDK.

I pulled it once with the equivalent of `ollama pull nomic-embed-text`
(through the HTTP API from the shop container). After that, embedding a
question takes a fraction of a second.

### 1.2 Chunking

**Chunking is** splitting a long document into smaller pieces before
embedding it. I did this because one vector for a whole product page is a
blurry average of everything on that page — title, specs, marketing text,
shipping notes. A customer's question usually matches *one part* of a product
("power", "12V", "fiberglass"), and a blurry average matches nothing well.

So for each product I create several chunks, each embedded separately:

| Chunk type | Content | Why |
|---|---|---|
| `title` | Title + category | The strongest signal; short and precise |
| `short_description` | Title + short description | The one-line summary of what it does |
| `description` | Title + ~500-char slices of the long description, 80-char overlap | Long text, split so each slice is about one idea |
| `features` | Title + feature list (brand, specs, options) | Spec questions ("12V 10 amps") live here |

Two details I learned to care about:

- **Overlap (80 chars):** when I slice a description every ~500 characters, a
  sentence can be cut in half at the boundary. Overlapping the slices means
  the cut sentence appears whole in at least one chunk.
- **Prefixing with the title:** a description chunk that says *"allows
  installers to manage power to multiple cameras"* means more when the
  embedding also sees *"CCTV Power Supply Unit 12V 10 Amps."* in front of it.
  Context makes vectors sharper.

I also de-duplicated identical chunks (the imported catalogue repeats itself)
and stripped HTML before embedding — tags are noise to the model.

### 1.3 pgvector — how it works

**pgvector is** an extension for PostgreSQL that adds a `vector` column type
and similarity operators. I used it because I already run Postgres on the
server, so my "vector database" is just one more table — no new paid service,
no extra system to back up.

The pieces:

- `embedding vector(768)` — the column stores the 768 numbers.
- `embedding <=> query_vector` — the **cosine distance** operator. Cosine
  distance measures the angle between two vectors: `0` means identical
  direction (same meaning), `1` means unrelated, `2` means opposite.
  Similarity is `1 - distance`, so higher is better and `1.0` is a perfect
  match. I used cosine because embedding models are trained so that
  *direction* carries meaning, not length.
- **HNSW index** — without an index, Postgres compares the query against
  every chunk (fine for 1,500 chunks, slow for 1,500,000). HNSW
  (Hierarchical Navigable Small World) builds a graph where each vector
  links to its near neighbours, so search hops through the graph and finds
  close vectors in milliseconds. It is *approximate* — it can very rarely
  miss the single closest vector — which is a fine trade for a chatbot.
  I created it with:
  `CREATE INDEX ... USING hnsw (embedding vector_cosine_ops)`.

**Before doing so, ensure** the pgvector binaries actually exist in your
Postgres image. I learned this the hard way: my existing Postgres container
ran plain `postgres:14.5`, and although the Chungamama database had the
`vector` extension *registered*, the extension files were missing from the
image, so `CREATE EXTENSION vector` failed with
`could not open extension control file "vector.control"`. Rather than swap
the image under Chungamama's live database, I ran a **separate small
service** (`shopvectors`, image `pgvector/pgvector:pg14`, its own volume)
with its own database `jostech_shop_vectors` and its own user. The shop's
vectors can never touch Chungamama's data, and vice versa. That isolation is
worth more than saving one small container.

### 1.4 Hybrid search — why I kept keywords

I did **not** replace keyword search. I merged the two, because each is good
at what the other is bad at:

- Keyword search is exact: SKUs, "6 step", prices, budgets. Embeddings are
  fuzzy about numbers.
- Vector search understands intent: "keep thieves out" → electric fence,
  alarm. Keywords find nothing there.

Then I merged the scores. For each product:

- keyword score, normalised to 0–1 by dividing by the best keyword score;
- vector similarity (0–1) of its best-matching chunk;
- **keyword hit:** `final = 0.7 × keyword + 0.3 × similarity`
- **vector-only hit:** `final = 0.85 × similarity`, and only if
  `similarity ≥ 0.45` (below that it is probably noise)

The 0.85 discount means an exact keyword match still wins ties, but a strong
semantic match (say 0.75 → 0.64) beats weak keyword noise. FAQ intents
(delivery, returns, payment), budget parsing, category browsing and
"more info" detail keep priority exactly as before — semantics only joins
the general product search, plus a fallback in product-detail when keywords
find nothing.

---

## 2. What I built, step by step

### Step 1 — Config first

I put every knob in `config/chatbot.php`, driven by env vars with safe
defaults: `OLLAMA_URL`, `EMBED_MODEL`, `EMBED_DIMENSIONS`, `EMBED_TIMEOUT`,
`VECTOR_DB_HOST/PORT/DATABASE/USERNAME/PASSWORD`, `VECTOR_MIN_SIMILARITY`.
I did this because the same code must run on the server (Ollama at
`http://ollama:11434`, vectors at `shopvectors:5432`) and on a laptop via
docker-compose (service names differ), without code changes.

### Step 2 — The embedding client

`app/Services/EmbeddingService.php` is a thin HTTP client for Ollama's
`/api/embed`. It accepts a batch of texts (indexing embeds 16 products'
chunks per call) and — importantly — **returns `null` on any failure**
instead of throwing. Then every caller decides: indexing stops with a clear
error, but live chat just falls back to keywords. A chatbot that breaks when
a side service hiccups is worse than a slightly dumber chatbot.

Pitfall I hit: some imported product text contains **malformed UTF-8**, and
`json_encode` refuses it, so the whole embedding batch failed. I fixed it by
normalising text with `mb_convert_encoding($text, 'UTF-8', 'UTF-8')` before
sending. Lesson: catalogue data from the wild is dirty; sanitise at the
boundary.

### Step 3 — The vector store

`app/Services/VectorSearchService.php` talks to pgvector over PDO
(`pdo_pgsql` — **before doing so, ensure** your PHP image has that extension;
mine already did at runtime, and I added it to the repo `Dockerfile` with
`libpq-dev` so fresh builds keep it). It can:

- `ensureSchema()` — create extension, `product_chunks` table
  (`id, product_id, slug, chunk_type, content, embedding vector(768),
  updated_at`), a product index and the HNSW cosine index;
- `replaceProductChunks()` — delete + insert a product's chunks in one
  transaction, so re-indexing is idempotent and never half-updated;
- `search()` — embed the question, then
  `SELECT product_id, MAX(1 - (embedding <=> ?::vector)) ... GROUP BY product_id`
  to get each product's best chunk similarity.

Note the `MAX(...)` with `GROUP BY`: a product has several chunks, and I only
care about its single best-matching chunk.

### Step 4 — The indexer

`php artisan chatbot:index` (`app/Console/Commands/IndexChatbotVectors.php`)
walks all 332 products, builds chunks as described above, embeds them in
batches, and upserts. `--fresh` truncates first. I made it re-runnable
because the catalogue changes: after editing products, run it again and only
the changed products' chunks are replaced. It prints progress and final
counts, because a silent long-running job is impossible to trust.

### Step 5 — Hybrid search in the chatbot

In `ChatbotService`, the general search now calls `hybridSearch()`: run the
existing keyword search, run vector search on the raw question, merge with
the formula above, respecting the same category and budget filters for
vector-only hits. If Ollama or pgvector is down, `similarities` comes back
empty and the method returns pure keyword results — the customer never sees
an error.

### Step 6 — Deploy

Then I deployed the way this project always deploys: layered Docker image
over the previous one, `docker service update`, rollback tag kept
(`shop-local:rollback-vector-20261230`). Env vars were added to both the
CapRover app definition and the live Swarm service, so a CapRover redeploy
keeps them. File permissions matter: copied files must be `chmod 644` or
php-fpm returns 500s (bit me on the first chatbot deploy; I check every time
now). Finally I ran `php artisan chatbot:index --fresh` inside the live
container and tested real questions against the public site.

### Step 7 — Local development with docker-compose

So the project also runs on a laptop with minimal setup, I wrote
`docker-compose.yml`: the app, MariaDB, Postgres+pgvector, and Ollama with
an init service that pulls `nomic-embed-text` automatically. Then
`docker compose up --build` gives a working shop where
`php artisan chatbot:index` just works. See the README "Run locally"
section.

---

## 3. How to test and tune it

Ask questions with **no keyword overlap** — that is the whole point:

- "something to power my cameras" → CCTV power supply
- "climb to clean gutters" → ladder
- "keep thieves out of my compound" → electric fence / alarm

And confirm the exact stuff did not regress: "price of 6 step fiberglass
ladder", "CCTV camera under 10000", "more info on CCTV Power Supply Unit",
"delivery", "returns".

Tuning knobs, in the order I would touch them:

1. **`VECTOR_MIN_SIMILARITY` (0.45):** raise it if unrelated products sneak
   in; lower it if good semantic matches are missing. Print similarities
   while testing to see the actual numbers.
2. **Merge weights (0.7/0.3, 0.85):** raise the vector share if meaning
   should beat words more often.
3. **Chunk size (500/80):** smaller chunks = sharper matches, more storage;
   bigger = more context, blurrier.
4. **Model:** a bigger embedding model (e.g. `bge-m3`, 1024 dims) can be
   better, especially multilingual (Swahili questions!) — but changing model
   or dimensions means changing `EMBED_DIMENSIONS`, recreating the table and
   re-indexing everything. Vectors from different models are not comparable.

## 4. Failure modes I designed for

- **Ollama down / model missing** → embed returns null → keyword-only chat.
- **pgvector down / wrong password** → connection fails soft → keyword-only.
- **Slow embedding** → 3-second timeout on live questions (`EMBED_TIMEOUT`);
  indexing uses 120s because batches are big.
- **Stale index** → new products simply have no chunks until the next
  `chatbot:index`; keyword search still finds them.

## 5. Exercises to make it yours

1. Query the vector DB directly: embed "ladder" by hand via Ollama, then run
   the `<=>` query in `psql` and read the similarities.
2. Lower `VECTOR_MIN_SIMILARITY` to 0.3 and watch junk appear; raise to 0.6
   and watch good matches vanish. Now you *feel* what a threshold does.
3. Add a synonym chunk type: for each product, embed a hand-written
   "customers might ask…" sentence. Measure the difference.
4. Try a Swahili question ("nataka ngazi" — I want a ladder) and see where
   nomic-embed-text struggles; that is your case for bge-m3.
5. Log unanswered questions for a week, then read them. Real customer
   language is the best tuning data there is.

## 6. Next steps I would take

- Re-index automatically when products change (model observer + queue job).
- A small reranker or cross-encoder for the top 10 — still free, still local.
- Only then consider an LLM writing the final answer from retrieved
  products (true RAG). Retrieval first, generation second: prices must stay
  exact, and on CPU a chat model is too slow for a shop widget today.

## 7. From chatbot to agent — the step-by-step build

Joe then said the words every builder both loves and fears: *"I do not
want anything hardcoded, I want all to be NLP even if it will take time…
it can even make orders, more like an agent than a chatbot, like a real
human support."* Here is exactly how I rebuilt it, step by step, so you
can rebuild it yourself.

### Step 8 — Choose the brain (model selection is an experiment)

**Concept.** An agent needs an *instruct* model that supports **tool
calling**: instead of only producing text, it can emit structured
requests like `search_products(query="CCTV power", max_price=2000)`.
Ollama exposes this on `/api/chat` when you pass a `tools` array.

**Why.** I benchmarked the two models already plausible on a 6-vCPU,
no-GPU box, with the same tool schema and prompt:
`qwen2.5:3b` (1.9 GB) vs `llama3.2` (2.0 GB). Before doing so, ensure
you measure *warm* behaviour separately from model load — the first
qwen call spent 28s just loading weights. Warm, qwen evaluated the
prompt in ~9s and generated ~9 tokens/s; llama took ~17s prompt eval
and ~4.5 tokens/s. Both emitted a correct tool call. I chose
**qwen2.5:3b** for speed and schema reliability, and made it
`LLM_MODEL`-configurable so the choice is reversible without code.

**Checkpoint.** `ollama pull qwen2.5:3b`, then one `/api/chat` call with
a `tools` array returns `message.tool_calls` — if you see that, your
model can be an agent.

### Step 9 — Index the shop's knowledge, not just products (RAG)

**Concept.** Retrieval-Augmented Generation: before answering, retrieve
relevant text chunks and put them in the model's context, so it answers
*from your documents* instead of its training memory.

**Why.** Delivery/returns/payment answers used to be strings in PHP —
exactly the hardcoding Joe rejected. The truth already existed on the
returns/terms/privacy/contact pages, so I indexed those pages into a
second pgvector table, `knowledge_chunks`, with the same chunking as
products (~700 chars, overlap), plus facts generated from live DB
records (pickup locations, category list). When a page changes,
`php artisan chatbot:index` refreshes the agent's knowledge — no code
change, no stale FAQ.

**Pitfall.** Blade files are not text: strip `{{-- comments --}}`,
`@php…@endphp`, `{{ expressions }}` and `@directives` before embedding,
or the model retrieves template syntax.

**Checkpoint.** Ask "what if my item arrives damaged?" — the answer
should paraphrase the returns page and link it, with the 48-hour rule
that only exists in that page.

### Step 10 — Give the model tools (the agent's hands)

**Concept.** Each tool is a JSON schema (name, description, parameters)
plus a server function. The model *decides*; the server *executes* and
returns JSON; the model reads the result and decides the next step.
That loop is the whole agent.

**What I built** (`app/Services/AgentTools.php`): `search_products`
(hybrid keyword+vector from Step 5), `get_product_details`,
`list_categories`, `shop_info` (knowledge RAG), `list_pickup_locations`,
`add_to_cart` / `view_cart` / `remove_from_cart` (Laravel session cart),
`prepare_order`, `create_order`, `get_order_status`.

**Why descriptions matter.** The tool description is a prompt. "Use for
any product need, price question, budget or comparison" teaches the
model *when* to reach for search better than any if-statement I wrote
before.

**Checkpoint.** "Something to power my cameras under 2000" should produce
a `search_products` call with `max_price=2000` in the server log/result,
not a guessed product.

### Step 11 — The agent loop and the grounding prompt

**Concept.** `ChatbotService::answer()` sends system prompt + history +
message + tools to Ollama; while the reply contains `tool_calls`,
execute them, append `role: tool` results, and ask again. Cap the
rounds (`AGENT_MAX_STEPS=6`) so a confused model cannot loop forever.

**Why the prompt is written like a contract.** It states grounding rules
(never invent products/prices/policy; facts only from tool results; if
retrieval is empty, say so and offer a human), style (explain why an
option fits, weave `[Title](url)` links into sentences, never bare
URLs), and ordering rules (collect name/phone/email/pickup, summarise,
wait for explicit confirmation, pay-on-collection, never ask for PINs).
Temperature stays low (0.3): I want faithfulness, not creativity.

**Checkpoint.** Ask for a product that does not exist ("do you sell
drones?"). A grounded agent searches, finds nothing relevant, and says
so — it does not hallucinate a drone with a price.

### Step 12 — Ordering safely (never trust the model with money)

**Concept.** The model proposes; deterministic server code disposes.
Three gates live in `AgentTools`, not the prompt:
1. `prepare_order` validates cart, pickup location, name/phone/email
   and stores a summary bound to a hash of the cart.
2. `create_order` refuses unless that exact summary exists **and** the
   customer's latest message contains an explicit confirmation.
3. Prices are re-read from the database inside the existing
   `CheckoutService` — the same validated flow as web checkout. Guest
   chat customers get an email-keyed account so orders/tracking reuse
   that flow unchanged. Order status additionally requires the phone
   or email on the order, so order numbers alone leak nothing.

**Why.** A prompt can be talked around; a server check cannot. This is
the line between a showcase demo and something you can put in front of
real customers.

**Checkpoint.** Try to make it order without confirming, or with a
changed cart after the summary — both must be refused with an
explanation, and no order row created.

### Step 13 — Streaming, because CPU inference is slow

**Concept.** A full agent turn is several model calls; on CPU that is
tens of seconds. Server-Sent Events let the server push `status`
("Searching the catalogue…"), then `token` events as the final reply
generates, then `done` with product cards/cart. The widget renders
tokens live, so the customer watches the agent think and type.

**Pitfall.** Escape-then-allowlist rendering matters even more with an
LLM: escape the whole reply, then convert only `[label](url)` links to
your own domain/relative paths/WhatsApp. Model output is untrusted
input, exactly like user input.

**Checkpoint.** Ask a question and watch status → streaming text →
cards, in that order, with working inline links.

### Step 14 — Verify like a customer, then clean up

I tested end to end through the public HTTPS API: semantic product
question, budget question, policy question (RAG), follow-up using
conversation history, unknown product (no hallucination), add-to-cart,
prepare → confirm → **real test order placed via chat**, order-status
lookup with phone verification, then cancelled the test order and
reported its number. Homepage and Chungamama checked untouched.

### Exercises (make it yours)

1. Swap `LLM_MODEL=llama3.2` and compare answer quality/latency on the
   same five questions. Which would you ship, and why?
2. Edit the returns page (e.g. 7 → 14 days), re-run `chatbot:index`,
   and watch the agent's answer change with zero code edits.
3. Add a tool: `compare_products` or `check_delivery_area`. Write its
   schema description first — that description *is* the training.
4. Log unanswered questions (empty retrieval) for a week; that log is
   your catalogue/content roadmap.


### Step 15 — Persistent history that survives logout, login and time

Joe asked for WhatsApp behaviour: chat today as a guest, come back
tomorrow still logged out and the chat is there; log in and it follows
your account; scroll up to load older messages a page at a time so the
server is not overloaded on first open.

**Concept — identity without an account.** Before doing so, ensure the
guest identifier is unguessable and useless if leaked from the database:
I generate a 64-character random token, put it in a one-year, httpOnly,
SameSite=Lax cookie, and store only its SHA-256 hash in
`chat_conversations.guest_token_hash`. The database never holds a token
that could impersonate a guest.

**Schema.** `chat_conversations` (user_id nullable, guest_token_hash
unique, last_message_at) and `chat_messages` (conversation, role,
content, meta JSON for product cards/cart, timestamps), indexed on
`(chat_conversation_id, id)` — that index is what makes cursor
pagination fast no matter how old the history gets.

**Merge on login.** When a request arrives authenticated and the browser
also carries a guest cookie, I adopt the guest conversation into the
account (or move its messages into the account's existing conversation
and delete the guest shell). From then on every device logged into that
account sees the same history; the guest cookie keeps working as a
pointer to the merged conversation.

**WhatsApp-style loading.** `GET /chatbot/history?limit=20` returns the
latest 20 messages; scrolling to the top fetches
`?before_id=<oldest-loaded-id>&limit=20` and prepends, preserving scroll
position. Cursor pagination (by id) instead of OFFSET means pages never
skip or repeat messages while new ones arrive, and each query touches
only 21 rows. The agent's context comes from the same store — the last
`AGENT_HISTORY_TURNS` turns — so memory survives reloads too, and the
client no longer sends history at all (server is the source of truth,
which also stops clients forging assistant turns).

**Privacy and retention.** Order status still requires order number
plus phone/email — history access alone reveals no orders. Retention is
`CHAT_HISTORY_RETENTION_DAYS` (default 730, so last year's chats are
there; 0 keeps forever), enforced by `php artisan chat:prune`.

**Checkpoint.** Chat as a guest, close the browser, reopen tomorrow:
history loads. Log in: same history, now on the account. Scroll up:
older pages load 20 at a time.

### Step 16 — The UX of latency: show the work, honestly

CPU inference takes tens of seconds, and a bare "Thinking…" feels
broken. Joe asked for the indicator to say what is actually happening
in the background, with blinking dots. Before doing so, ensure the
stages are *real*: fake timers that cycle messages regardless of
progress teach customers to distrust the UI. So each stage is emitted
by the server at the moment that pipeline step runs, over the same SSE
stream as the tokens:

- `Understanding your question` — request accepted, knowledge
  retrieval starting (RAG prefetch embeds the question and searches
  `knowledge_chunks` on every turn, so policy answers stay grounded
  even if the model forgets the `shop_info` tool);
- `Retrieving shop information` — passages found and injected;
- `Thinking about the best way to help` — first model turn;
- per tool, as executed: `Searching 332 products` (live count),
  `Retrieving product details`, `Browsing categories`,
  `Checking pickup locations`, `Adding to your cart`,
  `Counting your cart total`, `Calculating your order total`,
  `Placing your order`, `Checking your order status`;
- then tokens stream in — the reply visibly writes itself.

The widget renders the stage text with a CSS-animated ellipsis (three
dots blinking in sequence), fades between stages, announces changes
via `aria-live="polite"`, and disables animation under
`prefers-reduced-motion`. Lesson: perceived latency is a design
material — honest stages plus streaming turned a 60-second wait into
watching an assistant work.

### Step 17 — Human takeover and the Filament support inbox

Joe: *"a human can takeover the conversation in the chat, not on
WhatsApp… alert an admin, create admin dashboard for this maybe using
Filament from scratch… the user must also know who they are texting
with, Josphat, John etc, they should also be stored in db."*

**Agents are data.** `support_agents` links a user account to a display
name, title, avatar, availability and last-seen. Josphat is seeded from
the admin user; adding John is a row in the dashboard, not a deploy.

**State machine.** Each conversation is `ai`, `waiting_human`, `human`
or `resolved`, with `assigned_agent_id`. "Talk to human" (chip or the
agent's own `request_human` tool) flips state, writes a system message,
and alerts every available agent three ways: Filament database
notification, email, and the red waiting-count badge on the Support
Chats menu. While waiting/human the AI stops answering — the customer
is talking to a person now. Messages record `support_agent_id`, so the
widget header and bubbles show exactly who is speaking: "Jostech
Assistant (AI)" vs "Josphat • Support" with initials avatar and online
dot. The widget polls every 4s for human replies and state changes;
the dashboard thread polls too, so both sides feel live without
websockets.

**Filament from scratch.** `composer require filament/filament` +
`php artisan filament:install --panels` gave `/admin` with login;
I added resources for Support Chats (badge, filters, thread view with
reply/take-over/return-to-AI/resolve), Support Agents CRUD, and
read-only Products/Orders. Panel access is gated in
`User::canAccessPanel()`: admins and registered support agents only.
Sending a reply from the dashboard automatically takes over the chat
and writes "Josphat joined the chat" into the customer's widget.

**Checkpoint.** As a guest, tap Talk to human → dashboard badge lights
up → reply as Josphat → widget header flips to "Josphat • Support" and
the reply appears with his name → Return to AI → header flips back.
