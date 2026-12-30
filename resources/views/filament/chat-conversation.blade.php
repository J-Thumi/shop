<x-filament-panels::page>
    @php
        $messages = $this->threadMessages();
        $total = $this->totalMessages();
        $stateMeta = match ($record->state) {
            'waiting_human' => ['label' => 'Waiting for human', 'color' => 'danger', 'dot' => 'bg-red-500'],
            'human' => ['label' => 'Human agent', 'color' => 'success', 'dot' => 'bg-emerald-500'],
            'resolved' => ['label' => 'Resolved', 'color' => 'gray', 'dot' => 'bg-gray-400'],
            default => ['label' => 'AI assistant', 'color' => 'info', 'dot' => 'bg-sky-500'],
        };
        $lastDate = null;
        $lastSender = null;
    @endphp

    <style>
        .chat-bubble { max-width: 78%; }
        @media (max-width: 640px) { .chat-bubble { max-width: 88%; } }
        .chat-thread { scroll-behavior: smooth; }
        @media (prefers-reduced-motion: reduce) { .chat-thread { scroll-behavior: auto; } }
    </style>

    <div wire:poll.4s x-data="chatThread()" x-init="init()" class="space-y-4">
        {{-- ── Header: who, status, actions ─────────────────────────────── --}}
        <div class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-gray-200 text-sm font-bold text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                    {{ $this->customerInitials() }}
                </div>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="truncate text-base font-semibold text-gray-950 dark:text-white">{{ $this->customerName() }}</span>
                        <x-filament::badge :color="$stateMeta['color']">
                            <span class="mr-1 inline-block h-1.5 w-1.5 rounded-full {{ $stateMeta['dot'] }}"></span>
                            {{ $stateMeta['label'] }}
                        </x-filament::badge>
                    </div>
                    <div class="mt-0.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-gray-500 dark:text-gray-400">
                        <span>{{ $record->user?->email ?? 'Guest visitor (no account)' }}</span>
                        <span>Chat #{{ $record->id }}</span>
                        <span>{{ $total }} {{ \Illuminate\Support\Str::plural('message', $total) }}</span>
                        @if ($record->last_message_at)
                            <span>Last activity {{ $record->last_message_at->diffForHumans() }}</span>
                        @endif
                        @if ($record->state === 'waiting_human' && $record->handoff_requested_at)
                            <span class="font-semibold text-red-600 dark:text-red-400">Waiting since {{ $record->handoff_requested_at->format('H:i') }} ({{ $record->handoff_requested_at->diffForHumans() }})</span>
                        @endif
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($record->assignedAgent)
                        <span class="flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-amber-400 text-[11px] font-bold text-zinc-950">{{ $record->assignedAgent->initials() }}</span>
                            {{ $record->assignedAgent->display_name }}
                            @if ($record->assignedAgent->isOnline())
                                <span class="h-2 w-2 rounded-full bg-emerald-500" title="Online"></span>
                            @endif
                        </span>
                    @endif
                    @if ($record->state !== 'human')
                        <x-filament::button size="sm" color="success" icon="heroicon-o-hand-raised" wire:click="takeOver">Take over</x-filament::button>
                    @endif
                    @if (in_array($record->state, ['human', 'waiting_human'], true))
                        <x-filament::button size="sm" color="gray" icon="heroicon-o-cpu-chip" wire:click="returnToAi">Return to AI</x-filament::button>
                    @endif
                    @if ($record->state !== 'resolved')
                        <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-check-circle"
                            wire:click="resolveConversation" wire:confirm="Resolve this conversation?">Resolve</x-filament::button>
                    @endif
                </div>
            </div>

            @if ($record->state === 'waiting_human')
                <div class="mt-3 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-300">
                    This customer asked for a human. The AI has stepped back — take over or reply below to join as yourself.
                </div>
            @elseif ($record->state === 'resolved')
                <div class="mt-3 rounded-xl bg-gray-100 px-3 py-2 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                    Resolved{{ $record->resolved_at ? ' '.$record->resolved_at->diffForHumans() : '' }}. Replying reopens the chat as a human conversation.
                </div>
            @endif
        </div>

        {{-- ── Thread ────────────────────────────────────────────────────── --}}
        <div class="relative">
            <div x-ref="thread" @scroll="onScroll()" data-count="{{ $messages->count() }}"
                 class="chat-thread max-h-[58vh] space-y-1 overflow-y-auto rounded-2xl border border-gray-200 bg-gray-50 p-3 dark:border-gray-800 dark:bg-gray-950/60 sm:p-4">
                @if ($total > $messages->count())
                    <div class="pb-2 text-center">
                        <button type="button" wire:click="loadOlder"
                                class="rounded-full bg-white px-3 py-1 text-xs font-medium text-gray-600 shadow-sm ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">
                            Load older messages (showing latest {{ $messages->count() }} of {{ $total }})
                        </button>
                    </div>
                @endif

                @forelse ($messages as $message)
                    @php
                        $dateKey = $message->created_at?->toDateString();
                        $isCustomer = $message->role === 'user' && $message->kind !== 'system';
                        $isAgent = $message->support_agent_id !== null;
                        $senderKey = $message->kind === 'system' ? 'system'
                            : ($isCustomer ? 'customer' : ($isAgent ? 'agent-'.$message->support_agent_id : 'ai'));
                        $grouped = $senderKey === $lastSender && $dateKey === $lastDate;
                        $senderName = $isCustomer ? $this->customerName()
                            : ($isAgent ? $message->supportAgent?->display_name : 'Jostech Assistant (AI)');
                    @endphp

                    @if ($dateKey !== $lastDate)
                        <div class="flex items-center gap-3 py-3" wire:key="date-{{ $dateKey }}">
                            <div class="h-px flex-1 bg-gray-200 dark:bg-gray-800"></div>
                            <span class="rounded-full bg-white px-2.5 py-0.5 text-[11px] font-semibold text-gray-500 shadow-sm ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-400 dark:ring-gray-700">
                                @if ($message->created_at?->isToday()) Today
                                @elseif ($message->created_at?->isYesterday()) Yesterday
                                @else {{ $message->created_at?->format('D, d M Y') }} @endif
                            </span>
                            <div class="h-px flex-1 bg-gray-200 dark:bg-gray-800"></div>
                        </div>
                        @php $grouped = false; @endphp
                    @endif

                    @if ($message->kind === 'system')
                        <div class="flex justify-center py-1" wire:key="msg-{{ $message->id }}">
                            <span class="rounded-full bg-gray-200/80 px-3 py-1 text-center text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                {{ $message->content }}
                                <span class="text-gray-400">· {{ $message->created_at?->format('H:i') }}</span>
                            </span>
                        </div>
                    @else
                        <div wire:key="msg-{{ $message->id }}"
                             class="flex items-end gap-2 {{ $isCustomer ? 'justify-start' : 'justify-end' }} {{ $grouped ? 'mt-0.5' : 'mt-3' }}">
                            @if ($isCustomer)
                                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-gray-300 text-[11px] font-bold text-gray-700 dark:bg-gray-700 dark:text-gray-100 {{ $grouped ? 'invisible' : '' }}">
                                    {{ $this->customerInitials() }}
                                </div>
                            @endif

                            <div class="chat-bubble">
                                @unless ($grouped)
                                    <div class="mb-1 flex items-baseline gap-2 {{ $isCustomer ? '' : 'justify-end' }}">
                                        <span class="text-xs font-semibold {{ $isAgent ? 'text-amber-600 dark:text-amber-400' : ($isCustomer ? 'text-gray-700 dark:text-gray-200' : 'text-indigo-600 dark:text-indigo-400') }}">
                                            {{ $senderName }}
                                        </span>
                                        <span class="text-[11px] text-gray-400" title="{{ $message->created_at?->format('d M Y, H:i') }}">
                                            {{ $message->created_at?->format('H:i') }}
                                        </span>
                                    </div>
                                @endunless

                                <div class="rounded-2xl px-3.5 py-2.5 text-sm leading-relaxed shadow-sm
                                    {{ $isCustomer
                                        ? 'rounded-bl-md border border-gray-200 bg-white text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-50'
                                        : ($isAgent
                                            ? 'rounded-br-md bg-zinc-950 text-white dark:bg-zinc-800'
                                            : 'rounded-br-md bg-indigo-600 text-white dark:bg-indigo-700') }}">
                                    {!! $this->renderContent($message->content) !!}

                                    @if (! empty($message->meta['products']))
                                        <div class="mt-2.5 grid gap-2 {{ count($message->meta['products']) > 1 ? 'sm:grid-cols-2' : '' }}">
                                            @foreach ($message->meta['products'] as $product)
                                                <a href="{{ $product['url'] ?? '#' }}" target="_blank" rel="noopener"
                                                   class="flex items-center gap-2.5 rounded-xl bg-white/95 p-2 text-left text-gray-900 no-underline shadow-sm transition hover:bg-white">
                                                    @if (! empty($product['image']))
                                                        <img src="{{ $product['image'] }}" alt="" loading="lazy"
                                                             class="h-11 w-11 shrink-0 rounded-lg object-cover">
                                                    @endif
                                                    <span class="min-w-0">
                                                        <span class="block truncate text-xs font-semibold">{{ $product['title'] ?? 'Product' }}</span>
                                                        <span class="block text-xs text-gray-500">
                                                            {{ $product['price_formatted'] ?? '' }}
                                                            @if (! empty($product['regular_price_formatted']))
                                                                <s class="text-gray-400">{{ $product['regular_price_formatted'] }}</s>
                                                            @endif
                                                            @if (! empty($product['category'])) · {{ $product['category'] }} @endif
                                                        </span>
                                                    </span>
                                                </a>
                                            @endforeach
                                        </div>
                                    @endif

                                    @if (! empty($message->meta['cart']['items']))
                                        <div class="mt-2.5 rounded-xl bg-white/95 p-2.5 text-gray-900 shadow-sm">
                                            <div class="text-[11px] font-bold uppercase tracking-wide text-gray-500">Cart at this point</div>
                                            @foreach ($message->meta['cart']['items'] as $item)
                                                <div class="mt-1 flex justify-between gap-3 text-xs">
                                                    <span class="truncate">{{ $item['quantity'] ?? 1 }} × {{ $item['title'] ?? 'Item' }}</span>
                                                    <span class="shrink-0 font-medium">KSh {{ number_format($item['line_total_kes'] ?? 0, 2) }}</span>
                                                </div>
                                            @endforeach
                                            <div class="mt-1.5 flex justify-between border-t border-gray-200 pt-1.5 text-xs font-bold">
                                                <span>Total</span>
                                                <span>KSh {{ number_format($message->meta['cart']['total_kes'] ?? 0, 2) }}</span>
                                            </div>
                                        </div>
                                    @endif

                                    @if ($grouped)
                                        <span class="mt-1 block text-right text-[10px] {{ $isCustomer ? 'text-gray-400' : 'text-white/60' }}">
                                            {{ $message->created_at?->format('H:i') }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            @unless ($isCustomer)
                                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-[11px] font-bold {{ $grouped ? 'invisible' : '' }}
                                    {{ $isAgent ? 'bg-amber-400 text-zinc-950' : 'bg-indigo-600 text-white' }}">
                                    {{ $isAgent ? $message->supportAgent?->initials() : 'AI' }}
                                </div>
                            @endunless
                        </div>
                    @endif

                    @php
                        $lastDate = $dateKey;
                        $lastSender = $senderKey;
                    @endphp
                @empty
                    <div class="py-14 text-center">
                        <div class="text-4xl">💬</div>
                        <p class="mt-2 text-sm font-medium text-gray-600 dark:text-gray-300">No messages yet</p>
                        <p class="text-xs text-gray-400">When the customer writes, the thread will appear here.</p>
                    </div>
                @endforelse
            </div>

            <button type="button" x-show="showNew" x-cloak @click="scrollToBottom(true)"
                    class="absolute bottom-3 left-1/2 -translate-x-1/2 rounded-full bg-zinc-950 px-3.5 py-1.5 text-xs font-semibold text-white shadow-lg ring-1 ring-white/20 hover:bg-zinc-800">
                ↓ New messages
            </button>
        </div>

        {{-- ── Composer (wire:ignore → polling can't eat the draft) ─────── --}}
        <div wire:ignore class="sticky bottom-0 z-10 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="mb-2 flex flex-wrap gap-1.5">
                @foreach (['Hi, thanks for reaching out. How can I help?', 'Let me check that for you.', 'Your order is being prepared.', 'Please share your order number.'] as $canned)
                    <button type="button" @click="draft = @js($canned); $refs.composer.focus()"
                            class="rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-medium text-gray-600 hover:bg-amber-100 hover:text-amber-800 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700">
                        {{ $canned }}
                    </button>
                @endforeach
            </div>
            <div class="flex items-end gap-2">
                <textarea x-ref="composer" x-model="draft" rows="1" maxlength="2000"
                          placeholder="Reply as {{ $this->currentAgent()?->display_name ?? 'yourself' }}…"
                          @keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); send(); }"
                          @input="autoGrow()"
                          class="max-h-36 min-h-[2.75rem] flex-1 resize-none rounded-xl border-gray-300 bg-white px-3.5 py-2.5 text-sm text-gray-900 focus:border-amber-500 focus:ring-amber-500 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-50"></textarea>
                <button type="button" @click="send()" :disabled="sending || ! draft.trim()"
                        class="flex h-11 shrink-0 items-center gap-1.5 rounded-xl bg-amber-400 px-4 text-sm font-bold text-zinc-950 shadow-sm transition hover:bg-amber-300 disabled:cursor-not-allowed disabled:opacity-40">
                    <span x-show="! sending">Send</span>
                    <span x-show="sending" x-cloak>Sending…</span>
                    <svg x-show="! sending" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="h-4 w-4">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 12 3.27 3.13a59.77 59.77 0 0 1 19.46 8.87 59.77 59.77 0 0 1-19.46 8.87L6 12Zm0 0h7.5" />
                    </svg>
                </button>
            </div>
            <div class="mt-1.5 flex flex-wrap justify-between gap-2 text-[11px] text-gray-400">
                <span>Sending takes over the chat — the customer sees your name. Draft is safe while the thread refreshes.</span>
                <span><span x-text="draft.length">0</span>/2000 · Enter to send · Shift+Enter for a new line</span>
            </div>
        </div>
    </div>

    <script>
        window.chatThread = window.chatThread || function () {
            return {
                draft: '',
                sending: false,
                showNew: false,
                nearBottom: true,
                lastCount: 0,
                init() {
                    const thread = this.$refs.thread;
                    this.lastCount = Number(thread.dataset.count || 0);
                    this.scrollToBottom(false);
                    // Polling morphs the thread: follow new messages only when
                    // the agent is already at the bottom, else show the pill
                    // and leave their reading position untouched.
                    new MutationObserver(() => {
                        const count = Number(thread.dataset.count || 0);
                        if (count !== this.lastCount) {
                            const grew = count > this.lastCount;
                            this.lastCount = count;
                            if (this.nearBottom) this.scrollToBottom(true);
                            else if (grew) this.showNew = true;
                        } else if (this.nearBottom) {
                            this.scrollToBottom(false);
                        }
                    }).observe(thread, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-count'] });
                },
                onScroll() {
                    const t = this.$refs.thread;
                    this.nearBottom = t.scrollHeight - t.scrollTop - t.clientHeight < 140;
                    if (this.nearBottom) this.showNew = false;
                },
                scrollToBottom(smooth) {
                    const t = this.$refs.thread;
                    t.scrollTo({ top: t.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
                    this.nearBottom = true;
                    this.showNew = false;
                },
                autoGrow() {
                    const el = this.$refs.composer;
                    el.style.height = 'auto';
                    el.style.height = Math.min(el.scrollHeight, 144) + 'px';
                },
                async send() {
                    const text = this.draft.trim();
                    if (! text || this.sending) return;
                    this.sending = true;
                    try {
                        await this.$wire.sendReplyWith(text);
                        this.draft = '';
                        this.$nextTick(() => { this.autoGrow(); this.scrollToBottom(true); this.$refs.composer.focus(); });
                    } finally {
                        this.sending = false;
                    }
                },
            };
        };
    </script>
</x-filament-panels::page>
