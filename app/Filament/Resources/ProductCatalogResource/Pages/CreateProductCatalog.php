<?php

namespace App\Filament\Resources\ProductCatalogResource\Pages;

use App\Filament\Resources\ProductCatalogResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateProductCatalog extends CreateRecord
{
    protected static string $resource = ProductCatalogResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['model_code'] = strtoupper(trim((string) $data['model_code']));

        return $data;
    }

    protected function afterCreate(): void
    {
        app(ActivityLogger::class)->log(
            'CATALOG_CREATED',
            "Created catalog model [{$this->record->model_code} - {$this->record->model_name}].",
            auth()->user(),
            'products_catalog',
            $this->record->id
        );
    }
}
