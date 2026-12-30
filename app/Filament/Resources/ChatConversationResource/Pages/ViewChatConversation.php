<?php

namespace App\Filament\Resources\ChatConversationResource\Pages;

use App\Filament\Resources\ChatConversationResource;
use App\Models\SupportAgent;
use App\Services\HandoffService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewChatConversation extends ViewRecord
{
    protected static string $resource = ChatConversationResource::class;

    protected string $view = 'filament.chat-conversation';

    public string $replyText = '';

    public function getTitle(): string
    {
        $customer = $this->record->user?->name ?? $this->record->user?->email ?? 'Guest';

        return 'Chat with '.$customer;
    }

    protected function agent(): ?SupportAgent
    {
        return SupportAgent::where('user_id', Auth::id())->first();
    }

    public function sendReply(): void
    {
        $agent = $this->agent();
        if (! $agent || trim($this->replyText) === '') {
            Notification::make()->title('You are not registered as a support agent')->danger()->send();

            return;
        }
        app(HandoffService::class)->replyAsAgent($this->record, $agent, trim($this->replyText));
        $this->replyText = '';
        $this->record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('takeOver')->label('Take over')->icon('heroicon-o-hand-raised')->color('success')
                ->visible(fn () => $this->record->state !== 'human')
                ->action(function () {
                    $agent = $this->agent();
                    if ($agent) {
                        app(HandoffService::class)->takeOver($this->record, $agent);
                        $this->record->refresh();
                        Notification::make()->title('You took over this chat')->success()->send();
                    }
                }),
            Action::make('returnToAi')->label('Return to AI')->icon('heroicon-o-cpu-chip')
                ->visible(fn () => in_array($this->record->state, ['human', 'waiting_human'], true))
                ->action(function () {
                    app(HandoffService::class)->returnToAi($this->record, $this->agent());
                    $this->record->refresh();
                }),
            Action::make('resolve')->label('Resolve')->icon('heroicon-o-check-circle')->color('gray')
                ->visible(fn () => $this->record->state !== 'resolved')
                ->action(function () {
                    app(HandoffService::class)->resolve($this->record);
                    $this->record->refresh();
                }),
        ];
    }
}
