<?php

namespace App\Jobs;

use App\Enums\AttachmentType;
use App\Models\Order;
use App\Models\User;
use App\Services\InvoicePdfService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GenerateOrderInvoicePdfJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $orderId,
        public readonly string $attachmentType,
        public readonly int $actorId,
    ) {}

    public function handle(InvoicePdfService $invoicePdfService): void
    {
        $order = Order::query()->find($this->orderId);
        $actor = User::query()->find($this->actorId);

        if (! $order || ! $actor) {
            return;
        }

        $type = AttachmentType::from($this->attachmentType);
        $invoicePdfService->generateAndAttach($order, $type, $actor);
    }
}
