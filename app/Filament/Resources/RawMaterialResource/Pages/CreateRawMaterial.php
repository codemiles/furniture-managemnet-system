<?php

namespace App\Filament\Resources\RawMaterialResource\Pages;

use App\Enums\StockMovementType;
use App\Filament\Resources\RawMaterialResource;
use App\Models\StockMovement;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateRawMaterial extends CreateRecord
{
    protected static string $resource = RawMaterialResource::class;

    protected function afterCreate(): void
    {
        if (bccomp((string) $this->record->current_stock, '0.00', 2) > 0) {
            StockMovement::query()->create([
                'item_type' => 'raw_material',
                'item_id' => $this->record->id,
                'movement_type' => StockMovementType::StockIn,
                'quantity' => $this->record->current_stock,
                'performed_by_id' => auth()->id(),
                'notes' => 'Opening stock on material creation.',
            ]);
        }

        app(ActivityLogger::class)->log(
            'RAW_MATERIAL_CREATED',
            "Created raw material [{$this->record->name}] ({$this->record->category}, unit: {$this->record->unit}).",
            auth()->user(),
            'raw_material',
            $this->record->id
        );
    }
}
