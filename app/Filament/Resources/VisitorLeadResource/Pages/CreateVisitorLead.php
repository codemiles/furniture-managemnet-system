<?php

namespace App\Filament\Resources\VisitorLeadResource\Pages;

use App\Filament\Resources\VisitorLeadResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateVisitorLead extends CreateRecord
{
    protected static string $resource = VisitorLeadResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['showroom_manager_id'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        app(ActivityLogger::class)->log(
            'VISITOR_LEAD_CREATED',
            "Logged visitor lead [{$this->record->visitor_name} - {$this->record->phone}].",
            auth()->user(),
            'visitor_lead',
            $this->record->id
        );
    }
}
