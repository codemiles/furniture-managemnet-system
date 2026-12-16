<?php

namespace App\Filament\Resources\VisitorLeadResource\Pages;

use App\Filament\Resources\VisitorLeadResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListVisitorLeads extends ListRecords
{
    protected static string $resource = VisitorLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Add Visitor Lead'),
        ];
    }
}
