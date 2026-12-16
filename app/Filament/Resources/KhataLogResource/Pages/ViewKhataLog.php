<?php

namespace App\Filament\Resources\KhataLogResource\Pages;

use App\Filament\Resources\KhataLogResource;
use App\Models\KhataLog;
use App\Services\ActivityLogger;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewKhataLog extends ViewRecord
{
    protected static string $resource = KhataLogResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->visible(fn (KhataLog $record): bool => Gate::allows('update', $record)),
            Actions\Action::make('verify_khata')
                ->label('Mark Verified by Admin')
                ->color('success')
                ->icon('heroicon-o-check-badge')
                ->requiresConfirmation()
                ->visible(fn (KhataLog $record): bool => Gate::allows('verify', $record))
                ->action(function (KhataLog $record): void {
                    $record->update([
                        'is_verified_by_admin' => true,
                        'verified_by_id' => auth()->id(),
                        'verified_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'KHATA_VERIFIED',
                        "Verified khata entry #{$record->id}.",
                        auth()->user(),
                        'khata_log',
                        $record->id
                    );

                    Notification::make()->title('Khata entry verified.')->success()->send();
                    $this->refreshFormData(['is_verified_by_admin', 'verified_by_id', 'verified_at']);
                }),
        ];
    }
}
