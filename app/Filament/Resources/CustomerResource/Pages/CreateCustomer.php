<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Resources\CustomerResource;
use App\Services\ActivityLogger;
use App\Services\SequenceService;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['customer_code'] = app(SequenceService::class)->nextCustomerCode();
        $data['created_by_id'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        app(ActivityLogger::class)->log(
            'CUSTOMER_CREATED',
            "Created customer [{$this->record->customer_code} - {$this->record->full_name}].",
            auth()->user(),
            'customer',
            $this->record->id
        );
    }
}
