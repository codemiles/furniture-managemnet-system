<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Resources\CustomerResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    protected function afterSave(): void
    {
        app(ActivityLogger::class)->log(
            'CUSTOMER_UPDATED',
            "Updated customer [{$this->record->customer_code} - {$this->record->full_name}].",
            auth()->user(),
            'customer',
            $this->record->id
        );
    }
}
