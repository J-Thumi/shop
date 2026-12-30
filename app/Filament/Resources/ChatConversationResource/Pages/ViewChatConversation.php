<?php

namespace App\Filament\Resources\ChatConversationResource\Pages;

use App\Filament\Resources\ChatConversationResource;
use App\Models\ChatMessage;
use App\Models\SupportAgent;
use App\Services\HandoffService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class ViewChatConversation extends ViewRecord
{
    protected static string $resource = ChatConversationResource::class;

    protected string $view = 'filament.chat-conversation';

    public string $replyText = '';

    /** Latest N messages shown; "Load older" grows this window. */
    public int $messageLimit = 100;

    public function getTitle(): string
    {
        return 'Chat with '.$this->customerName();
    }

    public function customerName(): string
    {
        return $this->record->user?->name
            ?? $this->record->user?->email
            ?? 'Guest visitor';
    }

    public function customerInitials(): string
    {
        $name = $this->record->user?->name ?? 'Guest';

        return collect(explode(' ', trim($name)))
            ->filter()
            ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
            ->take(2)->implode('') ?: 'G';
    }

    /** @return Collection<int, ChatMessage> oldest → newest within the window */
    public function threadMessages(): Collection
    {
        return $this->record->messages()
            ->with('supportAgent')
            ->orderByDesc('id')
            ->limit($this->messageLimit)
            ->get()
            ->reverse()
            ->values();
    }

    public function totalMessages(): int
    {
        return $this->record->messages()->count();
    }

    public function loadOlder(): void
    {
        $this->messageLimit += 100;
    }

    protected function agent(): ?SupportAgent
    {
        return SupportAgent::where('user_id', Auth::id())->first();
    }

    public function currentAgent(): ?SupportAgent
    {
        return $this->agent();
    }

    public function sendReply(): void
    {
        $this->sendReplyWith($this->replyText);
        $this->replyText = '';
    }

    /** Called from the Alpine composer so polling never eats the draft. */
    public function sendReplyWith(string $text): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        $agent = $this->agent();
        if (! $agent) {
            Notification::make()
                ->title('You are not registered as a support agent')
                ->body('Add yourself under Support Agents before replying.')
                ->danger()->send();

            return;
        }
        app(HandoffService::class)->replyAsAgent($this->record, $agent, $text);
        $this->record->refresh();
        $this->dispatch('chat-message-sent');
    }

    public function takeOver(): void
    {
        $agent = $this->agent();
        if (! $agent) {
            Notification::make()->title('You are not registered as a support agent')->danger()->send();

            return;
        }
        app(HandoffService::class)->takeOver($this->record, $agent);
        $this->record->refresh();
        Notification::make()->title('You took over this chat')->success()->send();
    }

    public function returnToAi(): void
    {
        app(HandoffService::class)->returnToAi($this->record, $this->agent());
        $this->record->refresh();
        Notification::make()->title('Chat returned to the AI assistant')->success()->send();
    }

    public function resolveConversation(): void
    {
        app(HandoffService::class)->resolve($this->record);
        $this->record->refresh();
        Notification::make()->title('Conversation resolved')->success()->send();
    }

    /**
     * Safe mini-markdown for message bodies: escape everything first, then
     * allow **bold**, [label](internal-or-shop-url) links and bare order
     * numbers (linked to the admin orders search). No raw HTML survives.
     */
    public function renderContent(string $content): string
    {
        $html = e($content);

        $html = preg_replace_callback(
            '/\[([^\]]{1,200})\]\((https:\/\/shop\.jostech\.co\.ke\/[^\s)]+|\/[^\s)]*)\)/',
            fn ($m) => '<a href="'.e(html_entity_decode($m[2], ENT_QUOTES)).'" target="_blank" rel="noopener" class="underline decoration-2 underline-offset-2 font-medium hover:opacity-80">'.$m[1].'</a>',
            $html
        );

        $html = preg_replace('/\*\*([^*]{1,300})\*\*/', '<strong>$1</strong>', $html);

        $html = preg_replace_callback(
            '/(?<![\w\/">-])(ORD-\d{6}-[A-Z0-9]{6,})/',
            fn ($m) => '<a href="'.e(url('/admin/orders?tableSearch='.$m[1])).'" class="underline decoration-2 underline-offset-2 font-semibold hover:opacity-80">'.$m[1].'</a>',
            $html
        );

        return nl2br($html);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('takeOver')->label('Take over')->icon('heroicon-o-hand-raised')->color('success')
                ->visible(fn () => $this->record->state !== 'human')
                ->action(fn () => $this->takeOver()),
            Action::make('returnToAi')->label('Return to AI')->icon('heroicon-o-cpu-chip')
                ->visible(fn () => in_array($this->record->state, ['human', 'waiting_human'], true))
                ->action(fn () => $this->returnToAi()),
            Action::make('resolve')->label('Resolve')->icon('heroicon-o-check-circle')->color('gray')
                ->visible(fn () => $this->record->state !== 'resolved')
                ->requiresConfirmation()
                ->action(fn () => $this->resolveConversation()),
        ];
    }
}
