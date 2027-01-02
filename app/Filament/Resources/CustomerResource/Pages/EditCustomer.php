<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Resources\CustomerResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['edit_count'] = ((int) ($this->record->edit_count ?? 0)) + 1;
        $data['last_edited_at'] = now();
        $data['last_edited_by_id'] = auth()->id();

        return $data;
    }

    protected function afterSave(): void
    {
        app(ActivityLogger::class)->log(
            'CUSTOMER_UPDATED',
            "Updated customer [{$this->record->customer_code} - {$this->record->full_name}] (Edited {$this->record->edit_count}x).",
            auth()->user(),
            'customer',
            $this->record->id
        );
    }
}
