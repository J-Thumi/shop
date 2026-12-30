<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\SupportAgent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Human takeover state machine: ai -> waiting_human -> human -> ai/resolved.
 * Alerts go to every available support agent by email (log mailer until
 * SMTP is configured) and surface as a badge in the Filament dashboard.
 */
class HandoffService
{
    public function __construct(private ChatHistoryService $history) {}

    public function requestHuman(ChatConversation $conversation): array
    {
        if ($conversation->state === 'human' && $conversation->assignedAgent) {
            return $this->statePayload($conversation);
        }
        $conversation->update([
            'state' => 'waiting_human',
            'handoff_requested_at' => now(),
            'resolved_at' => null,
        ]);
        $this->systemMessage($conversation, 'You asked for a human. A support agent has been alerted and will join this chat shortly.');
        $this->alertAgents($conversation);

        return $this->statePayload($conversation);
    }

    public function takeOver(ChatConversation $conversation, SupportAgent $agent): void
    {
        $conversation->update([
            'state' => 'human',
            'assigned_agent_id' => $agent->id,
            'resolved_at' => null,
        ]);
        $agent->update(['last_seen_at' => now()]);
        $this->systemMessage($conversation, $agent->display_name.' joined the chat.');
    }

    public function returnToAi(ChatConversation $conversation, ?SupportAgent $agent = null): void
    {
        $name = $agent?->display_name ?? $conversation->assignedAgent?->display_name;
        $conversation->update(['state' => 'ai', 'assigned_agent_id' => null]);
        $this->systemMessage($conversation, ($name ? $name.' handed you back to ' : 'You are back with ')
            .'the Jostech Assistant (AI).');
    }

    public function resolve(ChatConversation $conversation): void
    {
        $conversation->update(['state' => 'resolved', 'resolved_at' => now()]);
        $this->systemMessage($conversation, 'This conversation was marked resolved. Send a message anytime to start again.');
    }

    public function replyAsAgent(ChatConversation $conversation, SupportAgent $agent, string $content): void
    {
        if ($conversation->state !== 'human' || $conversation->assigned_agent_id !== $agent->id) {
            $this->takeOver($conversation, $agent);
        }
        $conversation->messages()->create([
            'role' => 'assistant',
            'kind' => 'message',
            'support_agent_id' => $agent->id,
            'content' => $content,
        ]);
        $conversation->update(['last_message_at' => now()]);
        $agent->update(['last_seen_at' => now()]);
    }

    public function systemMessage(ChatConversation $conversation, string $content): void
    {
        $conversation->messages()->create([
            'role' => 'assistant', 'kind' => 'system', 'content' => $content,
        ]);
        $conversation->update(['last_message_at' => now()]);
    }

    public function statePayload(ChatConversation $conversation): array
    {
        $agent = $conversation->assignedAgent;
        $anyOnline = SupportAgent::where('is_available', true)->get()
            ->contains(fn (SupportAgent $a) => $a->isOnline());

        return [
            'state' => $conversation->state,
            'agent' => $agent ? [
                'name' => $agent->display_name,
                'title' => $agent->title,
                'initials' => $agent->initials(),
                'online' => $agent->isOnline(),
            ] : null,
            'human_available' => $anyOnline,
        ];
    }

    private function alertAgents(ChatConversation $conversation): void
    {
        $agents = SupportAgent::with('user')->where('is_available', true)->get();
        foreach ($agents as $agent) {
            try {
                $notification = \Filament\Notifications\Notification::make()
                    ->title('Customer waiting for a human')
                    ->body('A shop chat needs you. Tap to open the conversation.')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->danger()
                    ->actions([
                        \Filament\Actions\Action::make('open')
                            ->label('Open chat')
                            ->url(url('/admin/chat-conversations/'.$conversation->id)),
                    ]);
                // notifyNow: no queue worker runs on this deployment, and
                // a waiting customer cannot wait for one.
                $agent->user->notifyNow($notification->toDatabase());
            } catch (\Throwable $e) {
                Log::warning('chatbot.handoff_db_notification_failed', ['error' => $e->getMessage()]);
            }
            try {
                Mail::raw(
                    'A customer is waiting for a human in the Jostech Shop chat. '
                    .'Open the dashboard: '.url('/admin/chat-conversations/'.$conversation->id),
                    fn ($mail) => $mail->to($agent->user->email)
                        ->subject('Customer waiting for human support — Jostech Shop')
                );
            } catch (\Throwable $e) {
                Log::warning('chatbot.handoff_alert_failed', ['error' => $e->getMessage()]);
            }
        }
        Log::info('chatbot.handoff_requested', ['conversation_id' => $conversation->id]);
    }
}
