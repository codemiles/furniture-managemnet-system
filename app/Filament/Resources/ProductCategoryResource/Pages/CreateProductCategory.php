<?php

namespace App\Filament\Resources\ProductCategoryResource\Pages;

use App\Filament\Resources\ProductCategoryResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateProductCategory extends CreateRecord
{
    protected static string $resource = ProductCategoryResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['name'] = trim((string) $data['name']);

        return $data;
    }

    protected function afterCreate(): void
    {
        app(ActivityLogger::class)->log(
            'CATEGORY_CREATED',
            "Created model category [{$this->record->name}].",
            auth()->user(),
            'product_category',
            $this->record->id
        );
    }
}
