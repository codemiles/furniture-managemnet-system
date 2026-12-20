<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\Concerns\HasOrderFormUi;
use App\Filament\Resources\OrderResource\Pages\Concerns\HasQuickFill;
use App\Services\OrderWorkflowService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class CreateOrder extends CreateRecord
{
    use HasOrderFormUi;
    use HasQuickFill;

    protected static string $resource = OrderResource::class;

    protected static string $view = 'filament.resources.order-resource.pages.order-form';

    protected function getHeaderActions(): array
    {
        return [
            $this->makeQuickFillHeaderAction(),
        ];
    }

    protected function afterFill(): void
    {
        $customerId = request()->integer('customer_id');
        if ($customerId > 0 && \App\Models\Customer::query()->whereKey($customerId)->exists()) {
            $this->data['customer_id'] = $customerId;
        }

        $productId = request()->integer('product_id');
        if ($productId > 0) {
            $product = \App\Models\ProductCatalog::query()
                ->where('is_active', true)
                ->find($productId);

            if ($product) {
                $uuid = (string) \Illuminate\Support\Str::uuid();
                $this->data['items'] = [
                    $uuid => [
                        'product_id' => $product->id,
                        'quantity' => 1,
                        'unit_price' => number_format((float) $product->standard_price, 2, '.', ''),
                        'wood_type' => $product->default_wood_type ?: null,
                        'polish_color' => $product->default_polish_color ?: null,
                        'size_type' => null,
                        'custom_size' => null,
                        'custom_notes' => null,
                        'color_photos' => [],
                        'reference_files' => [],
                    ],
                ];
            }
        }

        $this->initOrderFormUiDefaults();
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
