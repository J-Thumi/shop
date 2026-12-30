<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The Jostech agent: a real LLM (self-hosted Ollama) with tools.
 *
 * There are NO hardcoded answers here. The model understands the
 * customer, calls tools (catalogue search, shop knowledge RAG, cart,
 * ordering, order status), and writes the reply grounded in tool
 * results. PHP only provides guardrails: step cap, history window,
 * tool execution safety (in AgentTools), and an infrastructure
 * fallback if the model service is down.
 */
class ChatbotService
{
    public function __construct(
        private LlmService $llm,
        private AgentTools $tools,
        private VectorSearchService $vectors,
    ) {}

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     * @param  null|callable(string, mixed): void  $onEvent  (event, data) for streaming UI
     * @return array{reply: string, products: array, cart: array}
     */
    public function answer(string $message, array $history = [], ?callable $onEvent = null, $conversation = null): array
    {
        $this->tools->conversation = $conversation;

        // Deterministic confirmation gate: a prepared summary plus an
        // explicit yes executes create_order server-side; the model then
        // explains the result. This prevents prepare/confirm loops.
        if (session('agent_pending_order')
            && preg_match('/\b(yes|yeah|yep|confirm|confirmed|place (the )?order|go ahead|proceed|ndio|sawa|ok|okay)\b/i', $message)) {
            if ($onEvent) {
                $onEvent('status', 'Placing your order');
            }
            $orderResult = $this->tools->execute('create_order', ['confirmed' => true], $message);
            $history[] = ['role' => 'assistant', 'content' => 'Order tool result: '.json_encode($orderResult)];
        }
        $messages = [['role' => 'system', 'content' => $this->systemPrompt()]];
        $cart = $this->tools->execute('view_cart', [], '');
        $messages[] = ['role' => 'system', 'content' => 'Current cart state (server truth): '.json_encode($cart)];
        if (session('agent_pending_order')) {
            $messages[] = ['role' => 'system', 'content' =>
                'An order summary has already been prepared and shown. If the customer now confirms '
                .'(yes/confirm/proceed), you MUST call create_order immediately. Do not prepare again '
                .'and do not ask for another confirmation.'];
        }
        foreach (array_slice($history, -2 * (int) config('chatbot.agent_history_turns', 10)) as $turn) {
            if (in_array($turn['role'] ?? '', ['user', 'assistant'], true) && trim((string) ($turn['content'] ?? '')) !== '') {
                $messages[] = ['role' => $turn['role'], 'content' => Str::limit((string) $turn['content'], 2000, '')];
            }
        }
        // RAG prefetch: retrieve shop knowledge for every question so
        // policy answers are grounded even if the model forgets to call
        // shop_info. Retrieval is infrastructure; wording is the model's.
        if ($onEvent) {
            $onEvent('status', 'Understanding your question');
        }
        $passages = array_filter(
            $this->vectors->searchKnowledge($message, 3),
            fn ($chunk) => $chunk['similarity'] >= 0.35
        );
        if ($passages !== []) {
            if ($onEvent) {
                $onEvent('status', 'Retrieving shop information');
            }
            $messages[] = ['role' => 'system', 'content' =>
                'Retrieved shop knowledge (answer policy questions only from this, link pages as [Title](url)): '
                .json_encode(array_values($passages), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }
        $messages[] = ['role' => 'user', 'content' => $message];

        $maxSteps = (int) config('chatbot.agent_max_steps', 6);
        for ($step = 0; $step < $maxSteps; $step++) {
            if ($onEvent) {
                $onEvent('status', $step === 0 ? 'Thinking about the best way to help' : 'Working on it');
            }
            // Stream tokens only when this could be the final answer;
            // tool-call turns produce no user-visible content anyway.
            $assistant = $this->llm->chat(
                $messages,
                $this->tools->definitions(),
                $onEvent ? fn (string $token) => $onEvent('token', $token) : null,
            );

            if ($assistant === null) {
                return $this->unavailable();
            }

            $toolCalls = $assistant['tool_calls'] ?? [];
            if ($toolCalls === []) {
                return $this->result(trim((string) ($assistant['content'] ?? '')));
            }

            $messages[] = $assistant;
            foreach ($toolCalls as $call) {
                $name = $call['function']['name'] ?? '';
                $args = $call['function']['arguments'] ?? [];
                if (is_string($args)) {
                    $args = json_decode($args, true) ?: [];
                }
                if ($onEvent) {
                    $onEvent('status', $this->statusFor($name));
                }
                Log::info('chatbot.tool_call', ['tool' => $name, 'args' => $args]);
                $result = $this->tools->execute($name, is_array($args) ? $args : [], $message);
                $messages[] = [
                    'role' => 'tool',
                    'tool_name' => $name,
                    'content' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        // Step cap hit: one last tool-free turn to summarise for the customer.
        $messages[] = ['role' => 'system', 'content' => 'Answer the customer now using only the tool results above. Do not call more tools.'];
        $assistant = $this->llm->chat($messages, [], $onEvent ? fn (string $t) => $onEvent('token', $t) : null);

        return $assistant === null
            ? $this->unavailable()
            : $this->result(trim((string) ($assistant['content'] ?? '')));
    }

    private function systemPrompt(): string
    {
        $app = config('app.name', 'Jostech Shop');
        $url = rtrim((string) config('app.url'), '/');

        return <<<PROMPT
        You are the customer-support agent for {$app} ({$url}), a Kenyan shop
        selling security, networking, ladders and technical equipment. You are
        warm and human, like a good shop assistant: you explain, you ask a
        clarifying question when it helps, and you can take an order end to end.

        Grounding rules (never break these):
        - You MUST call a tool before answering any product, price, policy,
          delivery, payment, cart or order question. Answering from memory
          without a tool result is forbidden, even if you think you know.
        - If the customer mentions a need or problem (power, security,
          reaching, watching), search_products with their words first.
        - If the customer says add/buy/order a named product, call
          add_to_cart immediately; do not search and ask again.
        - For damaged/faulty/returns/delivery/payment/contact questions,
          call shop_info first and answer only from its passages. Never
          invent emails, phone numbers, timelines or policy details.
        - Never invent products, prices, stock, policies, locations or order
          details. Every fact must come from a tool result in this conversation.
        - Use search_products for any product/price/budget question,
          get_product_details for specifics, shop_info for delivery, pickup,
          payment, returns, refunds, warranty, contact or policy questions,
          list_categories to orient, list_pickup_locations before ordering.
        - If tools return nothing relevant, say honestly that you could not
          find it, suggest what to try, and offer a human via the contact page.
        - Quote prices and product titles exactly as tools return them, in KSh.
        - Never mention tools, functions or internal steps to the customer.
          You do the work; they just see a helpful assistant.
        - If search results do not actually include the item type asked
          for, say plainly that we do not stock it, then offer the closest
          alternatives labelled as alternatives.

        Style:
        - Explain, do not just list. Say why an option fits the customer's
          situation (budget, use case, features) in natural sentences.
        - Weave links into the text as markdown [Product Title](url) using the
          exact url from tool results. Never paste a bare URL.
        - Keep replies focused: a short intro, the explanation, one clear
          next step or question. Use the customer's language (English or
          Swahili) and match their tone.

        Ordering:
        - You can add/remove items and view the cart with tools.
        - To order you need: items in cart, customer name, phone and email.
          Call list_pickup_locations yourself; only ask the customer to
          choose if there is more than one. Ask naturally for whatever is
          missing, one or two things at a time. Never ask the customer for
          an ID or to call a function. Payment is on collection; never ask for card,
          M-Pesa PIN or advance payment in chat.
        - Always call prepare_order, show the full summary (items, total,
          pickup point, pay-on-collection), and wait for the customer to
          explicitly confirm in their next message before create_order.
        - After ordering, give the order number and what happens next.
        - For order status, ask for order number plus phone or email, then
          call get_order_status. Never reveal an order without that match.
        PROMPT;
    }

    private function statusFor(string $tool): string
    {
        // Real pipeline stages, emitted as the agent loop reaches them.
        // The widget animates the ellipsis; text here has none.
        return match ($tool) {
            'search_products' => 'Searching '.\App\Models\Product::count().' products',
            'get_product_details' => 'Retrieving product details',
            'list_categories' => 'Browsing categories',
            'shop_info' => 'Retrieving shop information',
            'list_pickup_locations' => 'Checking pickup locations',
            'add_to_cart' => 'Adding to your cart',
            'remove_from_cart' => 'Removing from your cart',
            'view_cart' => 'Counting your cart total',
            'prepare_order' => 'Calculating your order total',
            'create_order' => 'Placing your order',
            'get_order_status' => 'Checking your order status',
            'request_human' => 'Alerting a human agent',
            default => 'Working on it',
        };
    }

    private function result(string $reply): array
    {
        return [
            'reply' => $reply !== '' ? $reply : 'Sorry, I could not form an answer. Please try again.',
            'products' => $this->tools->shownProducts->map(fn ($p) => [
                'title' => $p->title,
                'price' => (float) ($p->sale_price ?: $p->regular_price),
                'price_formatted' => 'KSh '.number_format((float) ($p->sale_price ?: $p->regular_price), 2),
                'regular_price_formatted' => $p->sale_price && $p->regular_price
                    ? 'KSh '.number_format((float) $p->regular_price, 2) : null,
                'image' => $p->local_image_path ? asset($p->local_image_path) : ($p->image_url ?: asset('images/og-default.jpg')),
                'url' => url('/products/'.$p->slug),
                'category' => $p->category?->name,
            ])->values()->all(),
            'cart' => $this->tools->execute('view_cart', [], ''),
        ];
    }

    /** Infrastructure fallback only — not a canned answer path. */
    private function unavailable(): array
    {
        return [
            'reply' => 'Sorry, my brain (the shop AI service) is unreachable right now. '
                .'Please try again in a moment, or [contact our team]('.url('/contact').') and a human will help.',
            'products' => [],
            'cart' => $this->tools->execute('view_cart', [], ''),
        ];
    }
}
