<?php

namespace App\Filament\Resources\ShowroomExpenseResource\Pages;

use App\Filament\Resources\ShowroomExpenseResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateShowroomExpense extends CreateRecord
{
    protected static string $resource = ShowroomExpenseResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['showroom_manager_id'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        app(ActivityLogger::class)->log(
            'SHOWROOM_EXPENSE_CREATED',
            "Recorded showroom expense [{$this->record->expense_head}] of BDT {$this->record->amount}.",
            auth()->user(),
            'showroom_expense',
            $this->record->id
        );
    }
}
