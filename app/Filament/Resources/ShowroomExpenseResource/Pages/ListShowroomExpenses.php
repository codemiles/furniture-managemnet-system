<?php

namespace App\Filament\Resources\ShowroomExpenseResource\Pages;

use App\Filament\Resources\ShowroomExpenseResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListShowroomExpenses extends ListRecords
{
    protected static string $resource = ShowroomExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Add Petty Cash Expense'),
        ];
    }
}
