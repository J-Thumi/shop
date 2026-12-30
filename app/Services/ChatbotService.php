<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Deterministic product/FAQ assistant for the storefront.
 *
 * Intentionally has no external LLM dependency: answers come from the live
 * catalogue and the shop's published policies, so prices are always current.
 * An LLM provider can be plugged in later behind answer() without changing
 * the controller or widget contract.
 */
class ChatbotService
{
    public function __construct(private ?VectorSearchService $vectors = null)
    {
        $this->vectors ??= app(VectorSearchService::class);
    }

    /** Words that carry no product meaning. */
    private const STOP_WORDS = [
        'the', 'a', 'an', 'and', 'or', 'for', 'with', 'of', 'to', 'in', 'on',
        'i', 'me', 'my', 'we', 'you', 'your', 'please', 'want', 'need', 'looking',
        'show', 'find', 'get', 'give', 'tell', 'what', 'which', 'how', 'much',
        'many', 'is', 'are', 'do', 'does', 'have', 'has', 'any', 'some',
        'price', 'prices', 'cost', 'costs', 'buy', 'sell', 'stock', 'available',
        'availability', 'kes', 'ksh', 'shillings', 'under', 'below', 'less',
        'than', 'over', 'above', 'more', 'between', 'around', 'about', 'best',
        'good', 'cheap', 'cheapest', 'expensive', 'top', 'options', 'option',
        'product', 'products', 'item', 'items', 'thing', 'things', 'script', 'alert',
        'info', 'information', 'detail', 'details', 'spec', 'specs', 'specification',
        'specifications', 'describe', 'description', 'feature', 'features', 'tell',
    ];

    /**
     * @param  array{category?: string|null, product?: string|null}  $context
     * @return array{reply: string, products: array, suggestions: array, context: array}
     */
    public function answer(string $message, array $context = []): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $message));
        $lower = Str::lower($text);

        if ($this->matches($lower, ['human', 'agent', 'person', 'talk to', 'call you', 'whatsapp', 'phone number', 'contact'])) {
            return $this->humanHandoff();
        }

        if (preg_match('/^(hi|hello|hey|habari|sasa|jambo|good (morning|afternoon|evening))\b/', $lower)) {
            return $this->result(
                "Hello! I'm the Jostech Assistant. Ask me about a product, a price, delivery, payment or returns — for example \"price of a 6 step ladder\" or \"CCTV camera under 10000\".",
                suggestions: ['Prices', 'Delivery', 'Returns', 'Payment']
            );
        }

        if ($this->matches($lower, ['thank', 'asante', 'great', 'perfect', 'sawa'])) {
            return $this->result('You are welcome! Anything else you would like me to find for you?');
        }

        if (preg_match('/\b(more info|more information|details?|tell me (more )?about|specs?|specifications?|features? of|describe)\b/', $lower)) {
            return $this->productDetail($lower, $context);
        }

        if ($this->matches($lower, ['return', 'refund', 'exchange', 'faulty', 'damaged', 'wrong item', 'warranty'])) {
            return $this->result(
                'Unused items can be returned within 7 days in their original packaging. '
                .'If an item arrives faulty, damaged or wrong, report it within 48 hours of delivery for a replacement or full refund including delivery. '
                .'Refunds go to your original payment method (or M-Pesa for pay-on-collection) within 3–5 business days after inspection. Full details: '.url('/returns'),
                suggestions: ['Delivery', 'Payment', 'Talk to human']
            );
        }

        if ($this->matches($lower, ['deliver', 'shipping', 'courier', 'pickup', 'pick up', 'collection', 'collect'])) {
            return $this->result(
                'Orders are collected from a pickup location you choose at checkout, and you pay when collecting. '
                .'Delivery areas, timelines and any delivery charges are confirmed during checkout or directly by our team before you complete the purchase — message us via the contact page for a delivery quote to your area.',
                suggestions: ['Payment', 'Returns', 'Talk to human']
            );
        }

        if ($this->matches($lower, ['pay', 'payment', 'mpesa', 'm-pesa', 'cash', 'card', 'till', 'paybill'])) {
            return $this->result(
                'You pay at your selected pickup location when collecting your items — no advance payment is taken on the website. '
                .'If you need a different arrangement, talk to our team and we will confirm what is possible for your order.',
                suggestions: ['Delivery', 'Returns', 'Talk to human']
            );
        }

        if ($this->matches($lower, ['where are you', 'location', 'located', 'address', 'shop located', 'opening', 'open hours', 'working hours'])) {
            return $this->result(
                'We serve customers across Kenya, with collection from pickup locations chosen at checkout. '
                .'For our current location details and hours, please use the contact page: '.url('/contact'),
                suggestions: ['Delivery', 'Talk to human']
            );
        }

        if ($this->matches($lower, ['order status', 'track', 'my order', 'order number'])) {
            return $this->result(
                'You can follow your order from your account under Orders, and the order confirmation includes tracking details. '
                .'If you cannot find it, contact our team with your order number and we will check for you.',
                suggestions: ['Talk to human', 'Delivery']
            );
        }

        if (in_array($lower, ['prices', 'price', 'price list', 'catalogue', 'catalog'], true)) {
            return $this->result(
                'Tell me the product and I will give you its price — for example "price of a CCTV camera" '
                .'or "ladder under 10000". You can also browse all products with prices here: '.url('/'),
                suggestions: ['Delivery', 'Returns', 'Payment']
            );
        }

        // "cheapest / most expensive" optionally within a category or search.
        if ($this->matches($lower, ['cheapest', 'lowest price', 'most expensive', 'highest price', 'premium'])) {
            $category = $this->resolveCategory($lower) ?? $this->categoryFromContext($context);
            $tokens = $this->tokens($lower);
            $products = $this->search($tokens, $category);
            if ($products->isEmpty() && $category) {
                $products = $category->products()->with('category')->get();
            }
            if ($products->isNotEmpty()) {
                $cheapest = $this->matches($lower, ['cheapest', 'lowest']);
                $sorted = $products->sortBy(fn (Product $p) => $this->price($p));
                $picked = ($cheapest ? $sorted->take(4) : $sorted->reverse()->take(4))->values();
                $label = $category ? ' in '.$category->name : '';

                return $this->result(
                    ($cheapest ? 'Here are the most affordable options' : 'Here are the premium options').$label.':',
                    $picked,
                    ['Delivery', 'Payment'],
                    ['category' => $category?->slug, 'product' => $picked->first()?->slug]
                );
            }
        }

        // Category browsing: "show me ladders", "what CCTV do you have".
        $category = $this->resolveCategory($lower);
        $budget = $this->parseBudget($lower);
        $tokens = $this->tokens($lower);

        if ($category && count($tokens) <= 2 && ! $budget) {
            $products = $category->products()->with('category')
                ->orderByRaw('COALESCE(sale_price, regular_price) ASC')
                ->take(4)->get();

            return $this->result(
                'Here are some popular '.$category->name.' options. See the full range here: '
                .rtrim(config('app.url'), '/').'/?category='.$category->slug,
                $products,
                ['Delivery', 'Payment'],
                ['category' => $category->slug, 'product' => $products->first()?->slug]
            );
        }

        // General product search, honouring budget and prior category context.
        if (! $category && $budget && empty($tokens)) {
            $category = $this->categoryFromContext($context);
        }

        $products = $this->hybridSearch($text, $tokens, $category, $budget);

        if ($products->isNotEmpty()) {
            $picked = $products->take(4)->values();
            $first = $picked->first();
            $intro = $budget
                ? 'Here is what fits your budget of KSh '.number_format($budget).':'
                : 'Here is what I found:';

            if ($this->matches($lower, ['price', 'cost', 'how much']) && $picked->count() === 1) {
                $intro = $first->title.' is KSh '.number_format($this->price($first), 2).'.';
            }

            return $this->result($intro, $picked, ['Delivery', 'Payment', 'Returns'], [
                'category' => $first->category?->slug,
                'product' => $first->slug,
            ]);
        }

        if ($budget && $category) {
            $cheapest = $category->products()->with('category')
                ->orderByRaw('COALESCE(sale_price, regular_price) ASC')->first();
            if ($cheapest) {
                return $this->result(
                    'Nothing in '.$category->name.' is under KSh '.number_format($budget)
                    .' right now. The most affordable option is '.$cheapest->title
                    .' at KSh '.number_format($this->price($cheapest), 2).'.',
                    collect([$cheapest]),
                    ['Talk to human'],
                    ['category' => $category->slug]
                );
            }
        }

        return $this->result(
            'I could not find a match for that. Try a product name or type — for example "fiberglass ladder", '
            .'"CCTV camera", "electric fence" — or ask about delivery, payment or returns. '
            .'You can also browse everything here: '.url('/'),
            suggestions: ['Prices', 'Delivery', 'Returns', 'Talk to human']
        );
    }


    /** Rich text detail for "more info / specs / tell me about <product>". */
    private function productDetail(string $lower, array $context): array
    {
        // Strip the intent phrase, prices ("KSh 1,500.00") and currency noise
        // so a pasted card line like "More info on CCTV Power Supply Unit
        // 12V 10 Amps KSh 1,500.00 Cctv" still matches the product title.
        $query = preg_replace('/\b(more info|more information|details?|tell me (more )?about|specs?|specifications?|features? of|describe|on|about)\b/', ' ', $lower);
        $query = preg_replace('/\b(ksh|kes)\s*[\d,]+(?:\.\d+)?/', ' ', $query);
        $query = preg_replace('/\b[\d,]{4,}(?:\.\d+)?\b/', ' ', $query);
        $tokens = $this->tokens($query);

        $product = null;
        if (! empty($tokens)) {
            $product = $this->search($tokens)->first();
        }
        if (! $product && $query !== '') {
            $similar = $this->vectors->search(trim($query), 1);
            $topId = array_key_first($similar);
            if ($topId && ($similar[$topId] ?? 0) >= 0.6) {
                $product = Product::with('category')->find($topId);
            }
        }
        if (! $product && ! empty($context['product'])) {
            $product = Product::with('category')->where('slug', $context['product'])->first();
        }
        if (! $product) {
            return $this->result(
                'Which product would you like more info on? Give me its name — for example "more info on CCTV power supply" — or search first and then ask "more info".',
                suggestions: ['Prices', 'Delivery', 'Talk to human']
            );
        }

        return $this->result(
            $this->detailText($product),
            collect([$product]),
            ['Delivery', 'Payment', 'Talk to human'],
            ['category' => $product->category?->slug, 'product' => $product->slug]
        );
    }

    private function detailText(Product $product): string
    {
        $features = is_array($product->features) ? $product->features : [];
        $featureValue = function (string $key) use ($features) {
            foreach ($features as $k => $v) {
                if (is_string($k) && Str::lower($k) === Str::lower($key) && is_scalar($v) && trim((string) $v) !== '') {
                    return trim((string) $v);
                }
                if (is_string($v) && preg_match('/^'.preg_quote($key, '/').'\s*[:\-]\s*(.+)$/i', trim($v), $m)) {
                    return trim($m[1]);
                }
            }

            return null;
        };

        $lines = [$product->title];
        if ($product->sale_price && $product->regular_price && (float) $product->sale_price < (float) $product->regular_price) {
            $save = round((1 - (float) $product->sale_price / (float) $product->regular_price) * 100);
            $lines[] = 'Price: KSh '.number_format((float) $product->sale_price, 2)
                .' (was KSh '.number_format((float) $product->regular_price, 2).', save '.$save.'%)';
        } else {
            $lines[] = 'Price: KSh '.number_format($this->price($product), 2);
        }
        if ($availability = $featureValue('Availability')) {
            $lines[] = 'Availability: '.$availability;
        }
        if ($product->category) {
            $lines[] = 'Category: '.$product->category->name;
        }
        if ($brand = $featureValue('Brand')) {
            $lines[] = 'Brand: '.$brand;
        }
        if ($product->product_id) {
            $lines[] = 'SKU: '.$product->product_id;
        }

        $short = $this->cleanText($product->short_description ?? '');
        $description = $this->cleanText($product->description ?? '');
        // Imported descriptions often repeat the title/short text up front.
        foreach ([$product->title, $short] as $prefix) {
            if ($prefix !== '' && Str::startsWith(Str::lower($description), Str::lower($prefix))) {
                $description = trim(Str::substr($description, strlen($prefix)), " \t\n\r\0\x0B-–—:");
            }
        }
        if ($short !== '' && ! Str::startsWith(Str::lower($short), Str::lower($product->title))) {
            $lines[] = $short;
        }
        if ($description !== '') {
            $lines[] = Str::limit($description, 700);
        }

        $featureLines = [];
        foreach ($features as $k => $v) {
            if (! is_scalar($v) || trim((string) $v) === '') {
                continue;
            }
            $label = is_string($k) ? trim($k) : null;
            if ($label && in_array(Str::lower($label), ['brand', 'sku', 'availability'], true)) {
                continue;
            }
            $value = trim((string) $v);
            if (preg_match('/^(brand|sku|availability)\s*[:\-]/i', $value)) {
                continue;
            }
            $featureLines[] = '• '.($label ? $label.': ' : '').$value;
            if (count($featureLines) >= 8) {
                break;
            }
        }
        if ($featureLines) {
            $lines[] = "Key features:\n".implode("\n", $featureLines);
        }

        $lines[] = 'Full details and ordering: '.url('/products/'.$product->slug);

        return implode("\n", $lines);
    }

    private function cleanText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $text)));
    }

    private function humanHandoff(): array
    {
        $whatsapp = preg_replace('/\D+/', '', (string) config('services.whatsapp.number'));
        $reply = 'Of course — our team can help directly via the contact page: '.url('/contact');
        if ($whatsapp) {
            $reply .= ' or on WhatsApp: https://wa.me/'.$whatsapp;
        }

        return $this->result($reply, suggestions: ['Prices', 'Delivery', 'Returns']);
    }


    /**
     * Hybrid search: keyword ranking merged with pgvector semantic
     * similarity. Exact keyword/SKU/budget behaviour is preserved; vector
     * matches surface products for meaning-based questions with little or
     * no keyword overlap. Falls back to keyword-only if Ollama/pgvector
     * are unavailable.
     */
    private function hybridSearch(string $text, array $tokens, ?Category $category = null, ?float $budget = null): Collection
    {
        $keyword = $this->search($tokens, $category, $budget);
        $similarities = $this->vectors->search($this->enrichQuery($text), 12);
        if ($similarities === []) {
            return $keyword;
        }

        $minSimilarity = (float) config('chatbot.vector_min_similarity', 0.45);
        $maxKeywordScore = max(1, (int) $keyword->max('chat_score'));

        // Strong exact keyword matches (SKUs, "6 step") should barely be
        // diluted by semantics; weak keyword results let meaning lead.
        $keywordWeight = $maxKeywordScore >= 25 ? 0.85 : 0.6;
        $merged = [];
        foreach ($keyword as $product) {
            $similarity = $similarities[$product->id] ?? 0.0;
            $product->chat_score = $keywordWeight * ($product->chat_score / $maxKeywordScore)
                + (1 - $keywordWeight) * $similarity;
            $merged[$product->id] = $product;
        }

        $vectorOnlyIds = array_filter(
            array_keys($similarities),
            fn ($id) => ! isset($merged[$id]) && $similarities[$id] >= $minSimilarity
        );
        if ($vectorOnlyIds !== []) {
            $query = Product::with('category')->whereIn('id', $vectorOnlyIds);
            if ($category) {
                $query->where('category_id', $category->id);
            }
            if ($budget) {
                $query->whereRaw('COALESCE(sale_price, regular_price) <= ?', [$budget]);
            }
            foreach ($query->get() as $product) {
                // Slight discount vs keyword hits so exact matches stay on top,
                // but a strong semantic match still beats weak keyword noise.
                $product->chat_score = 0.85 * $similarities[$product->id];
                $merged[$product->id] = $product;
            }
        }

        return collect($merged)->sortByDesc('chat_score')->values();
    }

    /** Expand problem-language into catalogue language for vector search. */
    private function enrichQuery(string $text): string
    {
        $expansions = [
            'thief' => 'electric fence razor wire burglar alarm security',
            'thieves' => 'electric fence razor wire burglar alarm security',
            'compound' => 'electric fence razor wire gate security',
            'gutter' => 'ladder reach height',
            'climb' => 'ladder steps reach height',
            'power my cameras' => 'CCTV power supply unit 12V',
            'fire' => 'fire extinguisher alarm smoke detector',
            'dark' => 'solar light floodlight security light',
        ];
        $lower = Str::lower($text);
        foreach ($expansions as $needle => $extra) {
            if (Str::contains($lower, $needle)) {
                $text .= ' '.$extra;
            }
        }

        return $text;
    }

    /** Ranked catalogue search. */
    private function search(array $tokens, ?Category $category = null, ?float $budget = null): Collection
    {
        if (empty($tokens) && ! $category && ! $budget) {
            return collect();
        }

        $query = Product::with('category');

        if ($category) {
            $query->where('category_id', $category->id);
        }

        if ($budget) {
            $query->whereRaw('COALESCE(sale_price, regular_price) <= ?', [$budget]);
        }

        $textTokens = array_values(array_filter($tokens, fn ($t) => ! is_numeric($t)));
        if (! empty($textTokens)) {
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
            ->map(function (Product $product) use ($tokens) {
                $product->chat_score = $this->score($product, $tokens);

                return $product;
            })
            ->filter(fn (Product $p) => empty($tokens) || $p->chat_score > 0)
            ->sortByDesc('chat_score')
            ->values();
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
            if (Str::contains($title, $token)) {
                $score += 10;
            }
            if (Str::contains($category, $token)) {
                $score += 6;
            }
            if (Str::contains($features, $token)) {
                $score += 3;
            }
            if (Str::contains($description, $token)) {
                $score += 2;
            }
            // Light stemming: "ladders" should still hit "ladder".
            $stem = rtrim($token, 's');
            if ($stem !== $token && strlen($stem) >= 3 && Str::contains($title, $stem)) {
                $score += 8;
            }
        }

        return $score;
    }

    private function resolveCategory(string $lower): ?Category
    {
        $normalize = fn (string $s) => trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(str_replace('&', ' and ', $s))));
        $needle = ' '.$normalize($lower).' ';
        $best = null;
        $bestLength = 0;

        foreach (Category::all() as $category) {
            foreach ([$category->name, str_replace('-', ' ', $category->slug)] as $form) {
                $form = $normalize($form);
                if ($form && Str::contains($needle, ' '.$form.' ') && strlen($form) > $bestLength) {
                    $best = $category;
                    $bestLength = strlen($form);
                }
            }
            // Single distinctive word from the category name, e.g. "ladders", "cctv".
            foreach (explode(' ', $normalize($category->name)) as $word) {
                if (strlen($word) >= 4 && ! in_array($word, ['products', 'accessories', 'equipment', 'systems', 'and'], true)
                    && Str::contains($needle, ' '.$word.' ') && strlen($word) > $bestLength) {
                    $best = $category;
                    $bestLength = strlen($word);
                }
            }
        }

        return $best;
    }

    private function categoryFromContext(array $context): ?Category
    {
        return ! empty($context['category'])
            ? Category::where('slug', $context['category'])->first()
            : null;
    }

    private function parseBudget(string $lower): ?float
    {
        if (preg_match('/(?:under|below|less than|max(?:imum)?|budget(?: of)?)\s*(?:ksh|kes)?\s*([\d,]+(?:\.\d+)?)\s*(k)?/', $lower, $m)) {
            $amount = (float) str_replace(',', '', $m[1]);

            return ($m[2] ?? '') === 'k' ? $amount * 1000 : $amount;
        }

        return null;
    }

    private function tokens(string $lower): array
    {
        $words = preg_split('/[^a-z0-9]+/', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn ($w) => ((strlen($w) >= 2 || is_numeric($w)) && ! (is_numeric($w) && (float) $w >= 1000))
            && ! in_array($w, self::STOP_WORDS, true)));
    }

    private function matches(string $lower, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (Str::contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function price(Product $product): float
    {
        return (float) ($product->sale_price ?: $product->regular_price);
    }

    private function result(string $reply, ?Collection $products = null, array $suggestions = [], array $context = []): array
    {
        return [
            'reply' => $reply,
            'products' => ($products ?? collect())->map(fn (Product $p) => [
                'title' => $p->title,
                'price' => $this->price($p),
                'price_formatted' => 'KSh '.number_format($this->price($p), 2),
                'regular_price_formatted' => $p->sale_price && $p->regular_price
                    ? 'KSh '.number_format((float) $p->regular_price, 2) : null,
                'image' => $p->local_image_path ? asset($p->local_image_path) : ($p->image_url ?: asset('images/og-default.jpg')),
                'url' => url('/products/'.$p->slug),
                'category' => $p->category?->name,
            ])->values()->all(),
            'suggestions' => $suggestions,
            'context' => array_filter($context),
        ];
    }
}
