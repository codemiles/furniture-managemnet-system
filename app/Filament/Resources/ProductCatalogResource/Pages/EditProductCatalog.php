<?php

namespace App\Filament\Resources\ProductCatalogResource\Pages;

use App\Filament\Resources\ProductCatalogResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditProductCatalog extends EditRecord
{
    protected static string $resource = ProductCatalogResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['model_code'] = strtoupper(trim((string) $data['model_code']));

        return $data;
    }

    protected function afterSave(): void
    {
        app(ActivityLogger::class)->log(
            'CATALOG_UPDATED',
            "Updated catalog model [{$this->record->model_code} - {$this->record->model_name}].",
            auth()->user(),
            'products_catalog',
            $this->record->id
        );
    }
}
