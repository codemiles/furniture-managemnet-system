<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Services\OrderWorkflowService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(OrderWorkflowService::class)->createOrder(auth()->user(), $data);
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->title('Cannot Create Order')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if (auth()->user()?->isRole(UserRole::ShowroomManager)) {
            return 'Order created & directly approved! Invoice PDF generated.';
        }

        return 'Order submitted for Showroom approval.';
    }
}
