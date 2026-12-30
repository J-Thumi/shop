<?php
namespace App\Filament\Resources;
use App\Filament\Resources\OrderResource\Pages;
use App\Models\Order;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';
    protected static ?string $slug = 'shop-orders';
    public static function table(Table $table): Table
    {
        return $table->poll('15s')->columns([
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('customer_name')->searchable(),
            TextColumn::make('customer_phone'),
            TextColumn::make('status')->badge(),
            TextColumn::make('total')->money('KES')->sortable(),
            TextColumn::make('placed_at')->dateTime()->sortable(),
        ])->defaultSort('placed_at', 'desc');
    }
    public static function getPages(): array { return ['index' => Pages\ListOrders::route('/')]; }
    public static function canCreate(): bool { return false; }
}
