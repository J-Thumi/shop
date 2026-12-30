{{-- Jostech Assistant floating chatbot. Vanilla JS, no dependencies. --}}
<div id="jostech-chatbot" class="fixed bottom-5 right-5 z-[60] font-sans">
    <button id="jostech-chat-toggle" type="button"
            aria-label="Open Jostech Assistant chat" aria-expanded="false" aria-controls="jostech-chat-panel"
            class="flex items-center gap-2 rounded-full bg-zinc-950 text-white pl-4 pr-5 py-3 shadow-2xl hover:bg-zinc-800 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 transition">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 text-brand-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 01-3.93-.81L3 20l.81-3.93A7.96 7.96 0 013 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
        </svg>
        <span class="text-sm font-semibold">Ask us</span>
    </button>

    <section id="jostech-chat-panel" role="dialog" aria-label="Jostech Assistant" aria-hidden="true"
             class="hidden absolute bottom-[4.5rem] right-0 w-[min(92vw,24rem)] max-h-[min(75vh,34rem)] flex-col overflow-hidden rounded-2xl bg-white shadow-2xl border border-zinc-200">
        <header class="flex items-center justify-between bg-zinc-950 text-white px-4 py-3">
            <div class="flex items-center gap-2.5 min-w-0">
                <span id="jostech-chat-avatar" class="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-bold">AI
                    <span id="jostech-chat-dot" class="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-emerald-400 ring-2 ring-zinc-950"></span>
                </span>
                <div class="min-w-0">
                    <p id="jostech-chat-name" class="font-bold text-sm truncate">Jostech Assistant (AI)</p>
                    <p id="jostech-chat-sub" class="text-xs text-zinc-400 truncate">Ask, compare, and even order</p>
                </div>
            </div>
            <button id="jostech-chat-close" type="button" aria-label="Close chat"
                    class="rounded-lg p-1.5 hover:bg-zinc-800 focus:outline-none focus:ring-2 focus:ring-brand-500">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </header>

        <div id="jostech-chat-messages" class="flex-1 overflow-y-auto px-3 py-3 space-y-3 bg-slate-50 text-sm" aria-live="polite"></div>

        <div id="jostech-chat-chips" class="flex flex-wrap gap-1.5 px-3 pb-2 bg-slate-50"></div>

        <form id="jostech-chat-form" class="flex items-center gap-2 border-t border-zinc-200 bg-white p-2.5">
            <label class="sr-only" for="jostech-chat-input">Ask about a product</label>
            <input id="jostech-chat-input" type="text" maxlength="500" autocomplete="off"
                   placeholder="Ask about a product or price…"
                   class="flex-1 min-w-0 rounded-xl border border-zinc-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-brand-500">
            <button type="submit" aria-label="Send message"
                    class="shrink-0 rounded-xl bg-brand-600 text-white px-3.5 py-2 text-sm font-semibold hover:bg-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-500">
                Send
            </button>
        </form>
    </section>
</div>
<style>
    .jostech-stage { transition: opacity .25s ease; }
    .jostech-dots span { animation: jostech-blink 1.2s infinite; opacity: .2; }
    .jostech-dots span:nth-child(2) { animation-delay: .2s; }
    .jostech-dots span:nth-child(3) { animation-delay: .4s; }
    @keyframes jostech-blink { 0%, 80%, 100% { opacity: .2; } 40% { opacity: 1; } }
    @media (prefers-reduced-motion: reduce) {
        .jostech-dots span { animation: none; opacity: .7; }
        .jostech-stage { transition: none; }
    }
</style>

<script>
(function () {
    var toggle = document.getElementById('jostech-chat-toggle');
    var panel = document.getElementById('jostech-chat-panel');
    var closeBtn = document.getElementById('jostech-chat-close');
    var messages = document.getElementById('jostech-chat-messages');
    var chips = document.getElementById('jostech-chat-chips');
    var form = document.getElementById('jostech-chat-form');
    var input = document.getElementById('jostech-chat-input');
    var greeted = false;
    var historyCursor = null;
    var historyHasMore = false;
    var loadingHistory = false;
    var lastMessageId = 0;
    var chatState = 'ai';
    var pollTimer = null;
    var endpoint = @json(url('/chatbot/stream'));
    var csrf = @json(csrf_token());

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    // Agent replies weave markdown [label](url) links into explanatory
    // sentences. Escape everything first, then convert ONLY allowlisted
    // links (this shop, relative paths, WhatsApp) to anchors, so model
    // output, catalogue text or user input can never inject HTML or
    // arbitrary URLs.
    function renderReply(text) {
        return esc(text).replace(
            /\[([^\]]+)\]\((https:\/\/shop\.jostech\.co\.ke[^\s)]*|\/[^\s)]*|https:\/\/wa\.me\/\d+)\)/g,
            function (match, label, url) {
                return '<a href="' + url + '" class="text-brand-700 font-semibold underline decoration-brand-300 underline-offset-2 hover:text-brand-800">' + label + '</a>';
            }
        ).replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    }

    function bubble(text, mine) {
        var wrap = document.createElement('div');
        wrap.className = mine ? 'flex justify-end' : 'flex justify-start';
        var b = document.createElement('div');
        b.className = mine
            ? 'max-w-[85%] rounded-2xl rounded-br-sm whitespace-pre-line bg-zinc-950 text-white px-3 py-2'
            : 'max-w-[85%] rounded-2xl rounded-bl-sm whitespace-pre-line bg-white border border-zinc-200 text-zinc-800 px-3 py-2';
        b.innerHTML = mine ? esc(text) : renderReply(text);
        wrap.appendChild(b);
        messages.appendChild(wrap);
        messages.scrollTop = messages.scrollHeight;
        return wrap;
    }

    function productCards(products) {
        if (!products || !products.length) return;
        var wrap = document.createElement('div');
        wrap.className = 'space-y-2';
        products.forEach(function (p) {
            var a = document.createElement('a');
            a.href = p.url;
            a.className = 'flex gap-3 rounded-xl bg-white border border-zinc-200 p-2 hover:border-brand-400 transition';
            a.innerHTML =
                '<img src="' + esc(p.image) + '" alt="" loading="lazy" class="w-14 h-14 rounded-lg object-cover bg-slate-100 shrink-0">' +
                '<span class="min-w-0">' +
                    '<span class="block font-semibold text-zinc-900 leading-snug">' + esc(p.title) + '</span>' +
                    '<span class="block text-brand-700 font-bold mt-0.5">' + esc(p.price_formatted) +
                    (p.regular_price_formatted ? ' <s class="text-zinc-400 font-normal text-xs">' + esc(p.regular_price_formatted) + '</s>' : '') +
                    '</span>' +
                    (p.category ? '<span class="block text-xs text-zinc-500">' + esc(p.category) + '</span>' : '') +
                '</span>';
            wrap.appendChild(a);
        });
        messages.appendChild(wrap);
        messages.scrollTop = messages.scrollHeight;
    }

    function renderChips(list) {
        chips.innerHTML = '';
        (list || []).forEach(function (label) {
            var c = document.createElement('button');
            c.type = 'button';
            c.textContent = label;
            c.className = 'rounded-full border border-brand-300 bg-white text-brand-700 text-xs font-semibold px-2.5 py-1 hover:bg-brand-50 focus:outline-none focus:ring-2 focus:ring-brand-500';
            c.addEventListener('click', function () { label === 'Talk to human' ? requestHuman() : send(label); });
            chips.appendChild(c);
        });
    }

    function send(text) {
        text = (text || '').trim();
        if (!text) return;
        bubble(text, true);
        renderChips([]);
        var typing = bubble('', false);
        var body = typing.firstChild;
        body.setAttribute('aria-live', 'polite');
        body.innerHTML = '<span class="jostech-stage">Understanding your question</span>'
            + '<span class="jostech-dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span>';
        var stageEl = body.querySelector('.jostech-stage');
        function setStage(text) {
            if (!stageEl || started) return;
            stageEl.style.opacity = '0';
            setTimeout(function () {
                stageEl.textContent = text.replace(/…$/, '').replace(/\.+$/, '');
                stageEl.style.opacity = '1';
            }, 150);
        }
        var replyText = '';
        var started = false;

        fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'text/event-stream',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({ message: text })
        }).then(function (r) {
            if (!r.ok || !r.body) throw new Error(r.status);
            var reader = r.body.getReader();
            var decoder = new TextDecoder();
            var buffer = '';
            function pump() {
                return reader.read().then(function (chunk) {
                    if (chunk.done) return;
                    buffer += decoder.decode(chunk.value, { stream: true });
                    var parts = buffer.split('\n\n');
                    buffer = parts.pop();
                    parts.forEach(function (part) {
                        var event = 'message', data = '';
                        part.split('\n').forEach(function (line) {
                            if (line.indexOf('event:') === 0) event = line.slice(6).trim();
                            if (line.indexOf('data:') === 0) data += line.slice(5).trim();
                        });
                        if (!data) return;
                        var payload;
                        try { payload = JSON.parse(data); } catch (e) { return; }
                        if (event === 'status' && !started) {
                            setStage(payload);
                        } else if (event === 'token') {
                            started = true;
                            replyText += payload;
                            body.innerHTML = renderReply(replyText);
                            messages.scrollTop = messages.scrollHeight;
                        } else if (event === 'done') {
                            applyState(payload);
                            replyText = payload.reply || replyText;
                            if (!replyText && (payload.state === 'human' || payload.state === 'waiting_human')) {
                                typing.remove();
                                pollNew();
                                return;
                            }
                            body.innerHTML = renderReply(replyText || 'Sorry, I could not answer that.');
                            productCards(payload.products);
                            renderChips(['Delivery', 'Returns', 'View my cart', 'Talk to human']);
                        }
                    });
                    return pump();
                });
            }
            return pump();
        }).catch(function () {
            body.textContent = 'Sorry, something went wrong. Please try again, or use the contact page.';
            renderChips(['Delivery', 'Returns', 'Talk to human']);
        });
    }

    function applyState(data) {
        if (!data || !data.state) return;
        chatState = data.state;
        var nameEl = document.getElementById('jostech-chat-name');
        var subEl = document.getElementById('jostech-chat-sub');
        var avatarEl = document.getElementById('jostech-chat-avatar');
        var dotEl = document.getElementById('jostech-chat-dot');
        if (data.state === 'human' && data.agent) {
            nameEl.textContent = data.agent.name + ' • ' + data.agent.title;
            subEl.textContent = data.agent.online ? 'Online now' : 'Support agent';
            avatarEl.firstChild.textContent = data.agent.initials;
            dotEl.className = 'absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full ring-2 ring-zinc-950 ' + (data.agent.online ? 'bg-emerald-400' : 'bg-zinc-500');
        } else if (data.state === 'waiting_human') {
            nameEl.textContent = 'Connecting you to a human…';
            subEl.textContent = 'An agent has been alerted';
            avatarEl.firstChild.textContent = '…';
        } else {
            nameEl.textContent = 'Jostech Assistant (AI)';
            subEl.textContent = 'Ask, compare, and even order';
            avatarEl.firstChild.textContent = 'AI';
            dotEl.className = 'absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-emerald-400 ring-2 ring-zinc-950';
        }
    }

    function pollNew() {
        fetch(@json(url('/chatbot/poll')) + '?after_id=' + lastMessageId, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                applyState(data);
                (data.messages || []).forEach(function (m) {
                    if (m.id <= lastMessageId) return;
                    lastMessageId = m.id;
                    if (m.role === 'user') return;
                    if (m.kind === 'system') {
                        var w = document.createElement('div');
                        w.className = 'flex justify-center';
                        w.innerHTML = '<span class="rounded-full bg-zinc-200 text-zinc-600 text-xs px-3 py-1 text-center">' + esc(m.content) + '</span>';
                        messages.appendChild(w);
                    } else {
                        var wrap = bubble('', false);
                        wrap.firstChild.innerHTML = (m.agent_name ? '<span class="block text-xs font-bold text-brand-700 mb-0.5">' + esc(m.agent_name) + '</span>' : '') + renderReply(m.content);
                        if (m.products && m.products.length) productCards(m.products);
                    }
                    messages.scrollTop = messages.scrollHeight;
                });
            }).catch(function () {});
    }

    function requestHuman() {
        fetch(@json(url('/chatbot/human')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: '{}'
        }).then(function (r) { return r.json(); }).then(function (data) {
            applyState(data);
            pollNew();
        }).catch(function () {});
    }

    // Persistent history, WhatsApp-style: latest 20 on open,
    // older pages of 20 when scrolling to the top.
    function loadHistory(beforeId) {
        if (loadingHistory) return;
        loadingHistory = true;
        var url = @json(url('/chatbot/history')) + '?limit=20' + (beforeId ? '&before_id=' + beforeId : '');
        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                historyHasMore = !!data.has_more;
                historyCursor = data.next_cursor;
                var oldHeight = messages.scrollHeight;
                var frag = document.createDocumentFragment();
                applyState(data);
                (data.messages || []).forEach(function (m) {
                    if (m.id > lastMessageId) lastMessageId = m.id;
                    var wrap = document.createElement('div');
                    wrap.className = m.role === 'user' ? 'flex justify-end' : 'flex justify-start';
                    var b = document.createElement('div');
                    b.className = m.role === 'user'
                        ? 'max-w-[85%] rounded-2xl rounded-br-sm whitespace-pre-line bg-zinc-950 text-white px-3 py-2'
                        : 'max-w-[85%] rounded-2xl rounded-bl-sm whitespace-pre-line bg-white border border-zinc-200 text-zinc-800 px-3 py-2';
                    if (m.kind === 'system') {
                        wrap.className = 'flex justify-center';
                        b.className = 'rounded-full bg-zinc-200 text-zinc-600 text-xs px-3 py-1 text-center';
                        b.textContent = m.content;
                    } else {
                        b.innerHTML = (m.agent_name ? '<span class="block text-xs font-bold text-brand-700 mb-0.5">' + esc(m.agent_name) + '</span>' : '')
                            + (m.role === 'user' ? esc(m.content) : renderReply(m.content));
                    }
                    wrap.appendChild(b);
                    frag.appendChild(wrap);
                });
                if (beforeId) {
                    messages.insertBefore(frag, messages.firstChild);
                    messages.scrollTop = messages.scrollHeight - oldHeight;
                } else {
                    messages.appendChild(frag);
                    messages.scrollTop = messages.scrollHeight;
                    if (!data.messages || !data.messages.length) {
                        bubble('Hello! I am the Jostech Assistant. Tell me what you need — I can explain options, compare prices, and even take your order.', false);
                    }
                    renderChips(['Delivery', 'Returns', 'View my cart', 'Talk to human']);
                }
            })
            .catch(function () { /* history is best-effort */ })
            .finally(function () { loadingHistory = false; });
    }

    messages.addEventListener('scroll', function () {
        if (messages.scrollTop < 40 && historyHasMore && historyCursor) {
            loadHistory(historyCursor);
        }
    });

    function openChat() {
        panel.classList.remove('hidden');
        panel.classList.add('flex');
        panel.setAttribute('aria-hidden', 'false');
        toggle.setAttribute('aria-expanded', 'true');
        if (!greeted) {
            greeted = true;
            loadHistory(null);
            pollTimer = setInterval(pollNew, 4000);
        }
        input.focus();
    }

    function closeChat() {
        panel.classList.add('hidden');
        panel.classList.remove('flex');
        panel.setAttribute('aria-hidden', 'true');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
    }

    toggle.addEventListener('click', function () {
        panel.classList.contains('hidden') ? openChat() : closeChat();
    });
    closeBtn.addEventListener('click', closeChat);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !panel.classList.contains('hidden')) closeChat();
    });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = input.value;
        input.value = '';
        send(text);
    });
})();
</script>
