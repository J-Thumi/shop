<?php
namespace App\Filament\Resources\SupportAgentResource\Pages;
use App\Filament\Resources\SupportAgentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
class ListSupportAgents extends ListRecords
{
    protected static string $resource = SupportAgentResource::class;
    protected function getHeaderActions(): array { return [CreateAction::make()]; }
}
