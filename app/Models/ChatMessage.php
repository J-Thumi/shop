<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    protected $fillable = ['chat_conversation_id', 'role', 'content', 'meta', 'support_agent_id', 'kind'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function supportAgent(): BelongsTo
    {
        return $this->belongsTo(SupportAgent::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }
}
