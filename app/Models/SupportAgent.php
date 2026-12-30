<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportAgent extends Model
{
    protected $fillable = ['user_id', 'display_name', 'title', 'avatar_path', 'is_available', 'last_seen_at'];

    protected function casts(): array
    {
        return ['is_available' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(ChatConversation::class, 'assigned_agent_id');
    }

    public function initials(): string
    {
        return collect(explode(' ', $this->display_name))
            ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
            ->take(2)->implode('');
    }

    public function isOnline(): bool
    {
        return $this->is_available
            && $this->last_seen_at
            && $this->last_seen_at->gt(now()->subMinutes(5));
    }
}
