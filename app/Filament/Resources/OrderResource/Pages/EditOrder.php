<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\AttachmentType;
use App\Enums\TransactionType;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\Concerns\HasInternalVoiceNote;
use App\Filament\Resources\OrderResource\Pages\Concerns\HasQuickFill;
use App\Models\Order;
use App\Services\OrderWorkflowService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class EditOrder extends EditRecord
{
    use HasInternalVoiceNote;
    use HasQuickFill;

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->makeQuickFillHeaderAction(),
            Actions\DeleteAction::make()
                ->using(fn (Order $record): bool => app(OrderWorkflowService::class)->deleteOrderBeforeApproval(auth()->user(), $record)),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Order $order */
        $order = $this->record->loadMissing(['items.attachments', 'attachments', 'paymentTransactions']);

        $data['items'] = $order->items->map(function ($item): array {
            return [
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'wood_type' => $item->wood_type,
                'polish_color' => $item->polish_color,
                'size_type' => $item->size_type,
                'custom_size' => $item->custom_size,
                'custom_notes' => $item->custom_notes,
                'product_sample_photos' => $item->attachments
                    ->where('attachment_type', AttachmentType::ProductSamplePhoto)
                    ->pluck('file_url')
                    ->values()
                    ->all(),
                'color_photos' => $item->attachments
                    ->where('attachment_type', AttachmentType::ColorSamplePhoto)
                    ->pluck('file_url')
                    ->values()
                    ->all(),
                'reference_files' => $item->attachments
                    ->where('attachment_type', AttachmentType::ReferenceDesign)
                    ->pluck('file_url')
                    ->values()
                    ->all(),
            ];
        })->all();

        $data['reference_files'] = $order->attachments
            ->whereNull('order_item_id')
            ->where('attachment_type', AttachmentType::ReferenceDesign)
            ->pluck('file_url')
            ->values()
            ->all();

        $data['is_free_delivery'] = $order->isFreeDelivery();
        if ($order->isDeliveryNotDecided()) {
            $data['delivery_charge'] = null;
        }

        $advanceTx = $order->paymentTransactions
            ->where('transaction_type', TransactionType::Advance)
            ->first();

        if ($advanceTx) {
            $data['advance_payment_method'] = $advanceTx->payment_method->value;
            $data['advance_reference_note'] = $advanceTx->reference_note;
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Order $record */
        try {
            $data = $this->resolveQuickFillCustomerOnSubmit($data);

            return app(OrderWorkflowService::class)->updateOrderBeforeApproval(auth()->user(), $record, $data);
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()
                ->title('Cannot Update Order')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }
}
