<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\UserStatus;
use App\Filament\Resources\UserResource;
use App\Services\ActivityLogger;
use App\Services\SessionRevocationService;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    private bool $passwordWasUpdated = false;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->passwordWasUpdated = false;

        if ($this->record->id === auth()->id()) {
            unset($data['role'], $data['status']);
        }

        if (filled($data['password'] ?? null)) {
            $this->passwordWasUpdated = true;
            $data['must_change_password'] = true;
            $data['password_changed_at'] = now();
        } else {
            unset($data['password']);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $this->record->syncRoles([$this->record->role->value]);

        if ($this->passwordWasUpdated || $this->record->status === UserStatus::Inactive) {
            app(SessionRevocationService::class)->revokeAllForUser($this->record);
        }

        if ($this->passwordWasUpdated) {
            $this->data['password'] = null;
            $this->data['password_confirmation'] = null;
            $this->dispatch('erp-reset-password-fields');

            app(ActivityLogger::class)->log(
                'PASSWORD_CHANGED',
                "Password changed for user {$this->record->name} [{$this->record->email}].",
                auth()->user(),
                'user',
                $this->record->id
            );
        }

        app(ActivityLogger::class)->log(
            'USER_UPDATED',
            "Updated staff user [{$this->record->email}] (role: {$this->record->role->value}, status: {$this->record->status->value}).",
            auth()->user(),
            'user',
            $this->record->id
        );
    }

    protected function getSavedNotificationTitle(): ?string
    {
        if ($this->passwordWasUpdated) {
            return "Password updated for {$this->record->name}";
        }

        return parent::getSavedNotificationTitle();
    }
}
