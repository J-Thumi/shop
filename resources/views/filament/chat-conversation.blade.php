<x-filament-panels::page>
    <div wire:poll.4s class="space-y-4">
        <div class="flex items-center gap-3">
            <x-filament::badge :color="match($record->state) { 'waiting_human' => 'danger', 'human' => 'success', 'resolved' => 'gray', default => 'info' }">
                {{ str_replace('_', ' ', $record->state) }}
            </x-filament::badge>
            @if($record->assignedAgent)
                <span class="text-sm text-gray-500">Agent: <strong>{{ $record->assignedAgent->display_name }}</strong></span>
            @endif
            <span class="text-sm text-gray-500">{{ $record->user?->email ?? 'Guest visitor' }}</span>
        </div>

        <div class="space-y-3 rounded-xl bg-gray-50 dark:bg-gray-900 p-4 max-h-[55vh] overflow-y-auto" id="chat-thread">
            @foreach($record->messages()->orderBy('id')->get() as $message)
                @if($message->kind === 'system')
                    <div class="flex justify-center">
                        <span class="rounded-full bg-gray-200 dark:bg-gray-800 text-gray-600 dark:text-gray-300 text-xs px-3 py-1">{{ $message->content }}</span>
                    </div>
                @elseif($message->role === 'user')
                    <div class="flex justify-start">
                        <div class="max-w-[75%] rounded-2xl rounded-bl-sm bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 px-3 py-2 text-sm whitespace-pre-line">{{ $message->content }}
                            <span class="block text-[10px] text-gray-400 mt-1">{{ $message->created_at?->format('d M H:i') }}</span>
                        </div>
                    </div>
                @else
                    <div class="flex justify-end">
                        <div class="max-w-[75%] rounded-2xl rounded-br-sm bg-zinc-950 text-white px-3 py-2 text-sm whitespace-pre-line">
                            <span class="block text-xs font-bold text-amber-400 mb-0.5">{{ $message->supportAgent?->display_name ?? 'Jostech Assistant (AI)' }}</span>
                            {{ $message->content }}
                            <span class="block text-[10px] text-gray-400 mt-1">{{ $message->created_at?->format('d M H:i') }}</span>
                        </div>
                    </div>
                @endif
            @endforeach
        </div>

        <form wire:submit="sendReply" class="flex gap-2">
            <input type="text" wire:model="replyText" placeholder="Reply as yourself…"
                   class="flex-1 rounded-xl border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm px-3 py-2.5 focus:ring-amber-500 focus:border-amber-500">
            <x-filament::button type="submit" icon="heroicon-o-paper-airplane">Send</x-filament::button>
        </form>
        <p class="text-xs text-gray-400">Sending a reply takes over the chat; the customer sees your name in the widget.</p>
    </div>
    <script>
        const thread = document.getElementById('chat-thread');
        if (thread) thread.scrollTop = thread.scrollHeight;
    </script>
</x-filament-panels::page>
