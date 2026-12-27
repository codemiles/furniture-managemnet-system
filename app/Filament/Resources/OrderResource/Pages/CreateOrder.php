<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\Concerns\HasInternalVoiceNote;
use App\Filament\Resources\OrderResource\Pages\Concerns\HasQuickFill;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Services\OrderWorkflowService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CreateOrder extends CreateRecord
{
    use HasInternalVoiceNote;
    use HasQuickFill;

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->makeQuickFillHeaderAction(),
        ];
    }

    protected function afterFill(): void
    {
        $customerId = request()->integer('customer_id');
        if ($customerId > 0 && Customer::query()->whereKey($customerId)->exists()) {
            $this->data['customer_id'] = $customerId;
        }

        $productId = request()->integer('product_id');
        if ($productId > 0) {
            $product = ProductCatalog::query()
                ->where('is_active', true)
                ->find($productId);

            if ($product) {
                $uuid = (string) Str::uuid();
                $this->data['items'] = [
                    $uuid => [
                        'product_id' => $product->id,
                        'quantity' => 1,
                        'unit_price' => null,
                        'wood_type' => $product->default_wood_type ?: null,
                        'polish_color' => $product->default_polish_color ?: null,
                        'size_type' => null,
                        'custom_size' => null,
                        'custom_notes' => null,
                        'product_sample_photos' => [],
                        'color_photos' => [],
                        'reference_files' => [],
                    ],
                ];
            }
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $data = $this->resolveQuickFillCustomerOnSubmit($data);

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
