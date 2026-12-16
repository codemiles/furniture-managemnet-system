<?php

namespace App\Filament\Resources\KhataLogResource\Pages;

use App\Filament\Resources\KhataLogResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateKhataLog extends CreateRecord
{
    protected static string $resource = KhataLogResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['factory_manager_id'] = auth()->id();
        $data['is_verified_by_admin'] = false;

        return $data;
    }

    protected function afterCreate(): void
    {
        app(ActivityLogger::class)->log(
            'KHATA_UPLOADED',
            "Uploaded daily khata [{$this->record->category}] for {$this->record->entry_date->format('d M Y')}.",
            auth()->user(),
            'khata_log',
            $this->record->id
        );
    }
}
