<?php

namespace App\Console\Commands;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Console\Command;

/** Delete chat history older than CHAT_HISTORY_RETENTION_DAYS. */
class PruneChatHistory extends Command
{
    protected $signature = 'chat:prune';

    protected $description = 'Prune persistent chat history past the retention window';

    public function handle(): int
    {
        $days = (int) config('chatbot.history_retention_days', 730);
        if ($days <= 0) {
            $this->info('Retention disabled (keep forever).');

            return self::SUCCESS;
        }
        $cutoff = now()->subDays($days);
        $messages = ChatMessage::where('created_at', '<', $cutoff)->delete();
        $conversations = ChatConversation::where('last_message_at', '<', $cutoff)
            ->whereDoesntHave('messages')->delete();
        $this->info("Pruned {$messages} messages, {$conversations} empty conversations older than {$days} days.");

        return self::SUCCESS;
    }
}
