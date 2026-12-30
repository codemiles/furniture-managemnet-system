<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['must_change_password'] = false;
        $data['password_changed_at'] = now();

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->record->syncRoles([$this->record->role->value]);

        app(ActivityLogger::class)->log(
            'USER_CREATED',
            "Created staff user [{$this->record->email}] with role [{$this->record->role->value}].",
            auth()->user(),
            'user',
            $this->record->id
        );
    }
}
