<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Order;
use App\Models\PickupLocation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tools the LLM agent can call. The model decides; the server executes.
 *
 * Safety rules enforced here, never delegated to the model:
 * - prices/stock always re-read from the database at order time;
 * - create_order only runs after prepare_order produced a summary AND
 *   the customer's latest message explicitly confirms it;
 * - order status requires order number + matching phone or email;
 * - the cart lives in the Laravel session, scoped to this visitor.
 */
class AgentTools
{
    /** Products surfaced to the widget as cards during this turn. */
    public Collection $shownProducts;

    public function __construct(
        private VectorSearchService $vectors,
        private CheckoutService $checkout,
    ) {
        $this->shownProducts = collect();
    }

    /** Ollama tool schemas. */
    public function definitions(): array
    {
        $fn = fn (string $name, string $description, array $properties, array $required = []) => [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => [
                    'type' => 'object',
                    // (object) so empty properties encode as {} not [] —
                    // Ollama rejects [] with HTTP 400.
                    'properties' => (object) $properties,
                    'required' => $required,
                ],
            ],
        ];
        $str = ['type' => 'string'];
        $num = ['type' => 'number'];
        $int = ['type' => 'integer'];

        return [
            $fn('search_products', 'Search the catalogue by meaning and keywords. Use for any product need, price question, budget or comparison. Returns products with exact prices and links.',
                ['query' => $str, 'max_price' => $num, 'category' => $str, 'limit' => $int], ['query']),
            $fn('get_product_details', 'Full details for one product by slug or name: description, features, price, availability.',
                ['product' => $str], ['product']),
            $fn('list_categories', 'List product categories with counts and links.', []),
            $fn('shop_info', 'MUST call for delivery, pickup, payment, returns, refunds, warranty, damaged/faulty items, contact, terms, privacy. Answer only from returned passages.',
                ['query' => $str], ['query']),
            $fn('list_pickup_locations', 'List active pickup locations for ordering.', []),
            $fn('add_to_cart', 'MUST call when customer says add, buy or order a named product. Adds it to the cart.',
                ['product' => $str, 'quantity' => $int], ['product']),
            $fn('view_cart', 'Show current cart items and total.', []),
            $fn('remove_from_cart', 'Remove a product (slug or name) from the cart.',
                ['product' => $str], ['product']),
            $fn('prepare_order', 'Build an order summary from the cart with customer name, phone, email and pickup location id. Always call this and show the summary BEFORE create_order.',
                ['customer_name' => $str, 'customer_phone' => $str, 'customer_email' => $str, 'pickup_location_id' => $int, 'customer_note' => $str],
                ['customer_name', 'customer_phone', 'customer_email']),
            $fn('create_order', 'Place the prepared order. Only call after the customer explicitly confirmed the summary in their latest message.',
                ['confirmed' => ['type' => 'boolean']], ['confirmed']),
            $fn('get_order_status', 'Check an order by order number plus the phone or email used on the order.',
                ['order_number' => $str, 'phone_or_email' => $str], ['order_number', 'phone_or_email']),
            $fn('request_human', 'Hand the conversation to a human support agent in this chat. Call when the customer asks for a human or you cannot help.', []),
        ];
    }

    public function execute(string $name, array $args, string $lastUserMessage): array
    {
        return match ($name) {
            'search_products' => $this->searchProducts($args),
            'get_product_details' => $this->productDetails((string) ($args['product'] ?? '')),
            'list_categories' => $this->listCategories(),
            'shop_info' => $this->shopInfo((string) ($args['query'] ?? '')),
            'list_pickup_locations' => $this->pickupLocations(),
            'add_to_cart' => $this->addToCart((string) ($args['product'] ?? ''), max(1, min(99, (int) ($args['quantity'] ?? 1)))),
            'view_cart' => $this->viewCart(),
            'remove_from_cart' => $this->removeFromCart((string) ($args['product'] ?? '')),
            'prepare_order' => $this->prepareOrder($args),
            'create_order' => $this->createOrder((bool) ($args['confirmed'] ?? false), $lastUserMessage),
            'get_order_status' => $this->orderStatus((string) ($args['order_number'] ?? ''), (string) ($args['phone_or_email'] ?? '')),
            'request_human' => $this->requestHuman(),
            default => ['error' => "Unknown tool {$name}"],
        };
    }

    // ---- retrieval -----------------------------------------------------

    private function searchProducts(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        $maxPrice = isset($args['max_price']) ? (float) $args['max_price'] : null;
        $limit = max(1, min(8, (int) ($args['limit'] ?? 4)));
        $category = ! empty($args['category']) ? $this->resolveCategory((string) $args['category']) : null;

        $products = $this->hybridSearch($query, $category, $maxPrice)->take($limit)->values();
        $this->remember($products);

        return [
            'count' => $products->count(),
            'products' => $products->map(fn (Product $p) => $this->productSummary($p))->all(),
            'note' => $products->isEmpty()
                ? 'No matching products. Do not invent any; say we do not stock that and offer a human.'
                : 'Copy titles exactly, never rename. If none actually is the item type asked for, say we do not stock that and label these closest alternatives. Explain why each fits; link titles as [Title](url).',
        ];
    }

    private function productDetails(string $reference): array
    {
        $product = $this->findProduct($reference);
        if (! $product) {
            return ['error' => 'Product not found. Search first, do not invent details.'];
        }
        $this->remember(collect([$product]));

        return $this->productSummary($product) + [
            'description' => Str::limit($this->clean($product->description ?? ''), 1200),
            'short_description' => $this->clean($product->short_description ?? ''),
            'features' => $product->features,
        ];
    }

    private function listCategories(): array
    {
        return ['categories' => Category::withCount('products')->orderBy('name')->get()
            ->map(fn (Category $c) => [
                'name' => $c->name,
                'products' => $c->products_count,
                'url' => rtrim((string) config('app.url'), '/').'/?category='.$c->slug,
            ])->all()];
    }

    private function shopInfo(string $query): array
    {
        $chunks = $this->vectors->searchKnowledge($query, 4);

        return [
            'passages' => $chunks,
            'note' => $chunks === []
                ? 'No knowledge retrieved. Say you are not sure and offer a human; do not invent policy.'
                : 'Answer only from these passages; link the page as [Title](url).',
        ];
    }

    private function pickupLocations(): array
    {
        return ['pickup_locations' => PickupLocation::where('is_active', true)->orderBy('name')->get()
            ->map(fn (PickupLocation $l) => [
                'id' => $l->id, 'name' => $l->name, 'address' => $l->address, 'phone' => $l->phone,
            ])->all()];
    }

    // ---- cart (session-scoped) ----------------------------------------

    private function cartItems(): Collection
    {
        $cart = session('agent_cart', []);
        if ($cart === []) {
            return collect();
        }
        $products = Product::with('category')->whereIn('id', array_keys($cart))->get()->keyBy('id');

        return collect($cart)->map(fn ($qty, $id) => [
            'product' => $products[$id] ?? null,
            'quantity' => (int) $qty,
        ])->filter(fn ($row) => $row['product'] !== null)->values();
    }

    private function cartSummary(): array
    {
        $items = $this->cartItems();
        $total = $items->sum(fn ($row) => $this->price($row['product']) * $row['quantity']);

        return [
            'items' => $items->map(fn ($row) => [
                'title' => $row['product']->title,
                'slug' => $row['product']->slug,
                'url' => url('/products/'.$row['product']->slug),
                'quantity' => $row['quantity'],
                'unit_price_kes' => $this->price($row['product']),
                'line_total_kes' => round($this->price($row['product']) * $row['quantity'], 2),
            ])->all(),
            'total_kes' => round($total, 2),
            'payment' => 'Pay on collection at the pickup location.',
        ];
    }

    private function addToCart(string $reference, int $quantity): array
    {
        $product = $this->findProduct($reference);
        if (! $product) {
            return ['error' => 'Product not found; search first and confirm which product the customer means.'];
        }
        $cart = session('agent_cart', []);
        $cart[$product->id] = min(99, ($cart[$product->id] ?? 0) + $quantity);
        session(['agent_cart' => $cart]);
        session()->forget('agent_pending_order');
        $this->remember(collect([$product]));

        return ['added' => $product->title, 'quantity_in_cart' => $cart[$product->id]] + $this->cartSummary();
    }

    private function viewCart(): array
    {
        return $this->cartSummary();
    }

    private function removeFromCart(string $reference): array
    {
        $product = $this->findProduct($reference);
        $cart = session('agent_cart', []);
        if ($product && isset($cart[$product->id])) {
            unset($cart[$product->id]);
            session(['agent_cart' => $cart]);
            session()->forget('agent_pending_order');

            return ['removed' => $product->title] + $this->cartSummary();
        }

        return ['error' => 'That product is not in the cart.'] + $this->cartSummary();
    }

    // ---- ordering ------------------------------------------------------

    private function prepareOrder(array $args): array
    {
        $summary = $this->cartSummary();
        if ($summary['items'] === []) {
            return ['error' => 'Cart is empty. Add products before preparing an order.'];
        }
        $location = PickupLocation::where('is_active', true)->find((int) ($args['pickup_location_id'] ?? 0));
        if (! $location) {
            // One active location needs no customer choice; several do.
            $active = PickupLocation::where('is_active', true)->get();
            $location = $active->count() === 1 ? $active->first() : null;
        }
        if (! $location) {
            return ['error' => 'Pickup location unclear. Call list_pickup_locations yourself and ask the customer to choose by name.'];
        }
        $details = [
            'customer_name' => trim((string) ($args['customer_name'] ?? '')),
            'customer_phone' => trim((string) ($args['customer_phone'] ?? '')),
            'customer_email' => trim((string) ($args['customer_email'] ?? '')),
            'pickup_location_id' => $location->id,
            'customer_note' => trim((string) ($args['customer_note'] ?? '')) ?: null,
        ];
        if ($details['customer_name'] === '' || $details['customer_phone'] === ''
            || ! filter_var($details['customer_email'], FILTER_VALIDATE_EMAIL)) {
            return ['error' => 'Need a valid name, phone and email from the customer before preparing the order. Ask for the missing piece.'];
        }

        session(['agent_pending_order' => $details + ['cart_hash' => $this->cartHash()]]);

        return [
            'order_summary' => $summary + [
                'customer' => $details,
                'pickup_location' => ['name' => $location->name, 'address' => $location->address],
            ],
            'next_step' => 'Show this summary to the customer and ask them to confirm explicitly before calling create_order.',
        ];
    }

    private function createOrder(bool $confirmed, string $lastUserMessage): array
    {
        $pending = session('agent_pending_order');
        if (! $pending || ($pending['cart_hash'] ?? null) !== $this->cartHash()) {
            return ['error' => 'No prepared order matches the current cart. Call prepare_order and get confirmation first.'];
        }
        $affirmative = (bool) preg_match(
            '/\b(yes|yeah|yep|confirm|confirmed|place (the )?order|go ahead|proceed|ndio|sawa|ok|okay)\b/i',
            $lastUserMessage
        );
        if (! $confirmed || ! $affirmative) {
            return ['error' => 'Customer has not explicitly confirmed in their latest message. Show the summary and ask for a clear yes.'];
        }

        // The site's checkout is account-based; a chat guest gets an
        // account keyed by their email so the order, cart and tracking
        // all reuse the existing, validated checkout flow.
        $user = Auth::user() ?: User::firstOrCreate(
            ['email' => $pending['customer_email']],
            [
                'name' => $pending['customer_name'],
                'phone' => $pending['customer_phone'],
                'password' => Hash::make(Str::random(40)),
                'role' => 'customer',
            ]
        );

        $cart = $user->cart()->firstOrCreate([]);
        $cart->items()->delete();
        foreach ($this->cartItems() as $row) {
            $cart->items()->create(['product_id' => $row['product']->id, 'quantity' => $row['quantity']]);
        }

        try {
            $order = $this->checkout->placeOrder($user, [
                'customer_name' => $pending['customer_name'],
                'customer_phone' => $pending['customer_phone'],
                'pickup_location_id' => $pending['pickup_location_id'],
                'customer_note' => $pending['customer_note'],
            ]);
        } catch (ValidationException $e) {
            return ['error' => 'Order could not be placed: '.implode(' ', $e->validator->errors()->all())];
        }

        session()->forget(['agent_cart', 'agent_pending_order']);
        try {
            Mail::to($order->customer_email)->send(new \App\Mail\OrderPlacedMail($order));
        } catch (\Throwable) {
            // Mail is log-only until SMTP is configured; never undo an order.
        }

        return [
            'order_placed' => true,
            'order_number' => $order->order_number,
            'tracking_number' => $order->tracking_number,
            'total_kes' => (float) $order->total,
            'status' => $order->status,
            'payment' => 'Pay on collection.',
            'pickup_location' => $order->pickup_location_name,
            'items' => $order->items->map(fn ($i) => [
                'title' => $i->product_title, 'quantity' => $i->quantity, 'unit_price_kes' => (float) $i->unit_price,
            ])->all(),
        ];
    }

    private function orderStatus(string $orderNumber, string $phoneOrEmail): array
    {
        $order = Order::with('items')->where('order_number', trim($orderNumber))->first();
        $needle = Str::lower(trim($phoneOrEmail));
        $matches = $order && (
            Str::lower((string) $order->customer_email) === $needle
            || preg_replace('/\D+/', '', (string) $order->customer_phone) === preg_replace('/\D+/', '', $phoneOrEmail)
        );
        if (! $matches) {
            return ['error' => 'No order matches that number plus phone/email. Ask the customer to double-check; do not reveal other orders.'];
        }

        return [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'total_kes' => (float) $order->total,
            'placed_at' => optional($order->placed_at)->toDateTimeString(),
            'pickup_location' => $order->pickup_location_name,
            'items' => $order->items->map(fn ($i) => [
                'title' => $i->product_title, 'quantity' => $i->quantity,
            ])->all(),
        ];
    }

    public ?\App\Models\ChatConversation $conversation = null;

    private function requestHuman(): array
    {
        if (! $this->conversation) {
            return ['error' => 'No conversation context.'];
        }
        $payload = app(HandoffService::class)->requestHuman($this->conversation);

        return ['handoff' => $payload, 'note' => 'Tell the customer a human has been alerted and will join this chat.'];
    }

    // ---- search internals (retrieval, not answers) ---------------------

    private function hybridSearch(string $query, ?Category $category, ?float $maxPrice): Collection
    {
        $tokens = $this->tokens(Str::lower($query));
        $keyword = $this->keywordSearch($tokens, $category, $maxPrice);
        $similarities = $this->vectors->search($query, 12);
        if ($similarities === []) {
            return $keyword;
        }
        $min = (float) config('chatbot.vector_min_similarity', 0.45);
        $maxScore = max(1, (int) $keyword->max('chat_score'));
        $weight = $maxScore >= 25 ? 0.85 : 0.6;
        $merged = [];
        foreach ($keyword as $product) {
            $product->chat_score = $weight * ($product->chat_score / $maxScore)
                + (1 - $weight) * ($similarities[$product->id] ?? 0.0);
            $merged[$product->id] = $product;
        }
        $extraIds = array_filter(array_keys($similarities),
            fn ($id) => ! isset($merged[$id]) && $similarities[$id] >= $min);
        if ($extraIds !== []) {
            $q = Product::with('category')->whereIn('id', $extraIds);
            if ($category) {
                $q->where('category_id', $category->id);
            }
            if ($maxPrice) {
                $q->whereRaw('COALESCE(sale_price, regular_price) <= ?', [$maxPrice]);
            }
            foreach ($q->get() as $product) {
                $product->chat_score = 0.85 * $similarities[$product->id];
                $merged[$product->id] = $product;
            }
        }

        return collect($merged)->sortByDesc('chat_score')->values();
    }

    private function keywordSearch(array $tokens, ?Category $category, ?float $maxPrice): Collection
    {
        $query = Product::with('category');
        if ($category) {
            $query->where('category_id', $category->id);
        }
        if ($maxPrice) {
            $query->whereRaw('COALESCE(sale_price, regular_price) <= ?', [$maxPrice]);
        }
        $textTokens = array_values(array_filter($tokens, fn ($t) => ! is_numeric($t)));
        if ($textTokens !== []) {
            $query->where(function ($q) use ($textTokens) {
                foreach ($textTokens as $token) {
                    $like = '%'.$token.'%';
                    $q->orWhere('title', 'like', $like)
                        ->orWhere('short_description', 'like', $like)
                        ->orWhere('features', 'like', $like)
                        ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like));
                }
            });
        }

        return $query->limit(150)->get()
            ->map(function (Product $p) use ($tokens) {
                $p->chat_score = $this->score($p, $tokens);

                return $p;
            })
            ->filter(fn (Product $p) => $tokens === [] || $p->chat_score > 0)
            ->sortByDesc('chat_score')->values();
    }

    private function score(Product $product, array $tokens): int
    {
        $title = Str::lower($product->title);
        $category = Str::lower($product->category?->name ?? '');
        $features = Str::lower(json_encode($product->features ?? []));
        $description = Str::lower(strip_tags($product->short_description ?? ''));
        $score = 0;
        foreach ($tokens as $token) {
            if (is_numeric($token)) {
                if (preg_match('/(^|[^0-9])'.preg_quote($token, '/').'([^0-9]|$)/', $title)) {
                    $score += 15;
                }
                continue;
            }
            $score += Str::contains($title, $token) ? 10 : 0;
            $score += Str::contains($category, $token) ? 6 : 0;
            $score += Str::contains($features, $token) ? 3 : 0;
            $score += Str::contains($description, $token) ? 2 : 0;
            $stem = rtrim($token, 's');
            if ($stem !== $token && strlen($stem) >= 3 && Str::contains($title, $stem)) {
                $score += 8;
            }
        }

        return $score;
    }

    private function tokens(string $lower): array
    {
        $stop = ['the', 'a', 'an', 'and', 'or', 'for', 'with', 'of', 'to', 'in', 'on', 'i', 'me', 'my',
            'please', 'want', 'need', 'looking', 'show', 'find', 'get', 'price', 'cost', 'buy', 'under',
            'below', 'than', 'kes', 'ksh', 'shillings', 'product', 'products'];
        $words = preg_split('/[^a-z0-9]+/', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words,
            fn ($w) => (strlen($w) >= 2 || is_numeric($w)) && ! (is_numeric($w) && (float) $w >= 1000)
                && ! in_array($w, $stop, true)));
    }

    private function findProduct(string $reference): ?Product
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        return Product::with('category')->where('slug', $reference)->first()
            ?? $this->hybridSearch($reference, null, null)->first();
    }

    private function resolveCategory(string $name): ?Category
    {
        $normalize = fn (string $s) => trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(str_replace('&', ' and ', $s))));
        $needle = $normalize($name);
        foreach (Category::all() as $category) {
            if ($needle === $normalize($category->name) || $needle === $normalize(str_replace('-', ' ', $category->slug))
                || Str::contains($normalize($category->name), $needle)) {
                return $category;
            }
        }

        return null;
    }

    private function productSummary(Product $p): array
    {
        return [
            'title' => $p->title,
            'slug' => $p->slug,
            'url' => url('/products/'.$p->slug),
            'price_kes' => $this->price($p),
            'regular_price_kes' => $p->sale_price ? (float) $p->regular_price : null,
            'category' => $p->category?->name,
            'availability' => $this->feature($p, 'Availability'),
            'brand' => $this->feature($p, 'Brand'),
            'sku' => $p->product_id,
            'summary' => Str::limit($this->clean($p->short_description ?? ''), 300),
        ];
    }

    private function feature(Product $p, string $key): ?string
    {
        foreach ((is_array($p->features) ? $p->features : []) as $k => $v) {
            if (is_string($k) && Str::lower($k) === Str::lower($key) && is_scalar($v) && trim((string) $v) !== '') {
                return trim((string) $v);
            }
        }

        return null;
    }

    private function remember(Collection $products): void
    {
        foreach ($products as $product) {
            if (! $this->shownProducts->contains('id', $product->id)) {
                $this->shownProducts->push($product);
            }
        }
        $this->shownProducts = $this->shownProducts->take(4)->values();
    }

    private function cartHash(): string
    {
        $cart = session('agent_cart', []);
        ksort($cart);

        return md5(json_encode($cart));
    }

    private function price(Product $p): float
    {
        return (float) ($p->sale_price ?: $p->regular_price);
    }

    private function clean(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $text)));
    }
}
