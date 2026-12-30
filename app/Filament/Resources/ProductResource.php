<?php
namespace App\Filament\Resources;
use App\Filament\Resources\ProductResource\Pages;
use App\Models\Product;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';
    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->searchable()->limit(60),
            TextColumn::make('category.name')->label('Category'),
            TextColumn::make('regular_price')->label('Price (KSh)')->money('KES')->sortable(),
            TextColumn::make('sale_price')->label('Sale (KSh)')->money('KES')->placeholder('—'),
        ])->defaultSort('title');
    }
    public static function getPages(): array { return ['index' => Pages\ListProducts::route('/')]; }
    public static function canCreate(): bool { return false; }
}
