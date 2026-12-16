<?php

namespace App\Filament\Resources\ProductCategoryResource\Pages;

use App\Filament\Resources\ProductCategoryResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditProductCategory extends EditRecord
{
    protected static string $resource = ProductCategoryResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['name'] = trim((string) $data['name']);

        return $data;
    }

    protected function afterSave(): void
    {
        app(ActivityLogger::class)->log(
            'CATEGORY_UPDATED',
            "Updated model category [{$this->record->name}].",
            auth()->user(),
            'product_category',
            $this->record->id
        );
    }
}
