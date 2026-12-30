<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ChatConversationResource\Pages;
use App\Models\ChatConversation;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ChatConversationResource extends Resource
{
    protected static ?string $model = ChatConversation::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'Support Chats';

    protected static ?string $modelLabel = 'Support Chat';

    public static function getNavigationBadge(): ?string
    {
        $waiting = ChatConversation::where('state', 'waiting_human')->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->poll('5s')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'assignedAgent'])->withCount('messages'))
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('state')->badge()
                    ->color(fn (string $state) => match ($state) {
                        'waiting_human' => 'danger',
                        'human' => 'success',
                        'resolved' => 'gray',
                        default => 'info',
                    })
                    ->formatStateUsing(fn (string $state) => str_replace('_', ' ', $state)),
                TextColumn::make('customer')
                    ->state(fn (ChatConversation $r) => $r->user?->name ?? $r->user?->email ?? 'Guest')
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('user',
                        fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))),
                TextColumn::make('assignedAgent.display_name')->label('Agent')->placeholder('—'),
                TextColumn::make('messages_count')->label('Messages'),
                TextColumn::make('last_message_at')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('state')->options([
                    'ai' => 'AI', 'waiting_human' => 'Waiting human',
                    'human' => 'Human', 'resolved' => 'Resolved',
                ]),
            ])
            ->defaultSort('last_message_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListChatConversations::route('/'),
            'view' => Pages\ViewChatConversation::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
