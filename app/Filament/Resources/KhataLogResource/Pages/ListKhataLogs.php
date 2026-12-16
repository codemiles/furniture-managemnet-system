<?php

namespace App\Filament\Resources\KhataLogResource\Pages;

use App\Filament\Resources\KhataLogResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListKhataLogs extends ListRecords
{
    protected static string $resource = KhataLogResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Upload Daily Khata'),
        ];
    }
}
