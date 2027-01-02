<?php

namespace App\Services;

use App\Enums\AttachmentType;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RevisionActionType;
use App\Enums\ServicingTicketStatus;
use App\Enums\StockMovementType;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\GenerateOrderInvoicePdfJob;
use App\Jobs\ProcessUploadedImageJob;
use App\Models\Customer;
use App\Models\DeliveryRecord;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\OrderChangeRequest;
use App\Models\OrderItem;
use App\Models\OrderRevision;
use App\Models\OrderStatusHistory;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\ServicingTicket;
use App\Models\ShowroomStock;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\BangladeshPhone;
use App\Support\ErpDate;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class OrderWorkflowService
{
    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly OrderCalculationService $calculator,
        private readonly InvoicePdfService $invoicePdfService,
        private readonly ActivityLogger $activityLogger,
        private readonly NotificationService $notificationService,
    ) {}

    /**
     * @param  array{
     *     customer_id: int,
     *     fulfillment_source: string|FulfillmentSource,
     *     expected_delivery_date: string,
     *     delivery_location?: string|null,
     *     discount?: int|float|string,
     *     delivery_charge?: int|float|string,
     *     advance_paid?: int|float|string,
     *     advance_payment_method?: string|PaymentMethod|null,
     *     advance_reference_note?: string|null,
     *     reference_files?: array<int, string>,
     *     items: array<int, array{
     *         product_id: int,
     *         quantity: int,
     *         unit_price: int|float|string,
     *         wood_type?: string|null,
     *         polish_color?: string|null,
     *         color_photos?: array<int, string>,
     *         custom_notes?: string|null,
     *         reference_files?: array<int, string>
     *     }>
     * }  $payload
     */
    public function createOrder(User $actor, array $payload): Order
    {
        if (! in_array($actor->role, [UserRole::SalesManager, UserRole::ShowroomManager, UserRole::Admin, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Sales Executive, Showroom Manager, Admin, or Super Admin can create orders.');
        }

        $isDirectApproval = $actor->isRole(UserRole::ShowroomManager);

        $isFreeDelivery = (bool) ($payload['is_free_delivery'] ?? false);
        $rawDeliveryCharge = $isFreeDelivery ? '0' : (filled($payload['delivery_charge'] ?? null) ? $payload['delivery_charge'] : '0');

        $calc = $this->calculator->calculate(
            $payload['items'] ?? [],
            $payload['discount'] ?? '0',
            $rawDeliveryCharge,
            $payload['advance_paid'] ?? '0',
            '0',
            false,
            $payload['mattress_price'] ?? '0',
        );
        // 3-state delivery: Free ONLY when explicitly ticked/flagged; 0/empty without flag = Not decided yet.
        $resolvedFreeDelivery = $isFreeDelivery;

        $advanceMethod = $this->resolveAdvanceMethod($calc['advance_paid'], $payload['advance_payment_method'] ?? null);
        $source = $payload['fulfillment_source'] instanceof FulfillmentSource
            ? $payload['fulfillment_source']
            : FulfillmentSource::from((string) $payload['fulfillment_source']);

        return DB::transaction(function () use ($actor, $isDirectApproval, $payload, $calc, $resolvedFreeDelivery, $advanceMethod, $source): Order {
            $invoiceNo = $this->sequenceService->nextInvoiceNumber();
            $trackingToken = bin2hex(random_bytes(24));
            $hasAdvance = bccomp($calc['advance_paid'], '0.00', 2) > 0;

            $order = Order::query()->create([
                'invoice_no' => $invoiceNo,
                'revision_no' => 0,
                'tracking_token' => $trackingToken,
                'customer_id' => $payload['customer_id'],
                'sales_manager_id' => $actor->id,
                'showroom_manager_id' => $isDirectApproval ? $actor->id : null,
                'fulfillment_source' => $source,
                'sub_total' => $calc['sub_total'],
                'discount' => $calc['discount'],
                'mattress_price' => $calc['mattress_price'],
                'delivery_charge' => $calc['delivery_charge'],
                'is_free_delivery' => $resolvedFreeDelivery,
                'grand_total' => $calc['grand_total'],
                'advance_paid' => $calc['advance_paid'],
                'total_paid' => $calc['total_paid'],
                'due_amount' => $calc['due_amount'],
                'payment_status' => $calc['payment_status'],
                'is_payment_verified' => $isDirectApproval && $hasAdvance,
                'order_date' => filled($payload['order_date'] ?? null)
                    ? Carbon::parse((string) $payload['order_date'])->toDateString()
                    : ErpDate::nowDhaka()->toDateString(),
                'expected_delivery_date' => $payload['expected_delivery_date'],
                'delivery_location' => $payload['delivery_location'] ?? null,
                'invoice_note' => filled($payload['invoice_note'] ?? null) ? trim((string) $payload['invoice_note']) : null,
                'quick_fill_extra_notes' => filled($payload['quick_fill_extra_notes'] ?? null) ? trim((string) $payload['quick_fill_extra_notes']) : null,
                'internal_note' => filled($payload['internal_note'] ?? null) ? trim((string) $payload['internal_note']) : null,
                'internal_voice_note_path' => $this->sanitizeVoiceNotePath($payload['internal_voice_note_path'] ?? null),
                'internal_voice_note_mime' => filled($payload['internal_voice_note_path'] ?? null) ? ($payload['internal_voice_note_mime'] ?? null) : null,
                'internal_voice_note_duration_seconds' => filled($payload['internal_voice_note_path'] ?? null) && isset($payload['internal_voice_note_duration_seconds'])
                    ? max(0, min(120, (int) $payload['internal_voice_note_duration_seconds']))
                    : null,
                'internal_status' => OrderStatus::PendingApproval,
            ]);

            $this->syncOrderItemsAndAttachments($order, $payload['items'], $calc['items'], $actor);

            foreach ($payload['reference_files'] ?? [] as $filePath) {
                $this->createAttachment($order, null, AttachmentType::ReferenceDesign, $filePath, $actor);
            }

            if ($hasAdvance && $advanceMethod !== null) {
                PaymentTransaction::query()->create([
                    'order_id' => $order->id,
                    'collected_by_id' => $actor->id,
                    'transaction_type' => TransactionType::Advance,
                    'amount' => $calc['advance_paid'],
                    'payment_method' => $advanceMethod,
                    'reference_note' => $payload['advance_reference_note'] ?? null,
                    'paid_at' => now(),
                ]);
            }

            if ($isDirectApproval) {
                $this->executeApproval($actor, $order, null, isDirectOrder: true);
            } else {
                OrderStatusHistory::query()->create([
                    'order_id' => $order->id,
                    'from_status' => null,
                    'to_status' => OrderStatus::PendingApproval->value,
                    'changed_by_id' => $actor->id,
                    'changed_by_role' => $actor->role->value,
                    'remarks' => 'Order created and submitted for approval.',
                ]);

                $modelCodes = $order->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
                $messageText = $modelCodes !== ''
                    ? "{$modelCodes} - Submitted by {$actor->name}"
                    : "{$order->invoice_no} - Submitted by {$actor->name}";

                $this->notificationService->notifyRole(
                    UserRole::ShowroomManager,
                    'New Order',
                    $messageText,
                    'order',
                    $order->id
                );

                $this->activityLogger->log(
                    'ORDER_CREATED',
                    "Created order [{$order->invoice_no}] (Grand Total: BDT {$order->grand_total}, Advance: BDT {$order->advance_paid}).",
                    $actor,
                    'order',
                    $order->id
                );
            }

            if (filled($order->internal_note) || filled($order->internal_voice_note_path)) {
                app(OrderInternalNoteService::class)->createMessage(
                    $order->fresh(),
                    $actor,
                    $order->internal_note,
                    $order->internal_voice_note_path,
                    $order->internal_voice_note_mime,
                    $order->internal_voice_note_duration_seconds,
                    (string) ($payload['internal_note_recipient_scope'] ?? 'everyone'),
                    (array) ($payload['internal_note_recipient_ids'] ?? []),
                );
            }

            return $order->fresh(['items', 'customer', 'paymentTransactions', 'attachments', 'statusHistory']);
        });
    }

    public function updateOrderBeforeApproval(User $salesManager, Order $order, array $payload): Order
    {
        if (! $salesManager->isRole(UserRole::SalesManager)) {
            throw new AuthorizationException('Only Sales Executive can edit orders before approval.');
        }

        if ((int) $order->sales_manager_id !== (int) $salesManager->id) {
            throw new AuthorizationException('You can only edit your own orders.');
        }

        if (! $order->internal_status->isEditableBySales()) {
            throw new AuthorizationException('This order is locked and can no longer be edited by Sales.');
        }

        $isFreeDelivery = (bool) ($payload['is_free_delivery'] ?? false);
        $rawDeliveryCharge = $isFreeDelivery ? '0' : (filled($payload['delivery_charge'] ?? null) ? $payload['delivery_charge'] : '0');

        $calc = $this->calculator->calculate(
            $payload['items'] ?? [],
            $payload['discount'] ?? '0',
            $rawDeliveryCharge,
            $payload['advance_paid'] ?? '0',
            '0',
            false,
            $payload['mattress_price'] ?? '0',
        );
        $resolvedFreeDelivery = $isFreeDelivery;

        $advanceMethod = $this->resolveAdvanceMethod($calc['advance_paid'], $payload['advance_payment_method'] ?? null);
        $source = $payload['fulfillment_source'] instanceof FulfillmentSource
            ? $payload['fulfillment_source']
            : FulfillmentSource::from((string) $payload['fulfillment_source']);

        return DB::transaction(function () use ($salesManager, $order, $payload, $calc, $resolvedFreeDelivery, $advanceMethod, $source): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->approved_at !== null || ! $locked->internal_status->isEditableBySales()) {
                throw new AuthorizationException('This order is locked and can no longer be edited by Sales.');
            }

            $oldVoicePath = $locked->internal_voice_note_path;
            $hasVoiceKey = array_key_exists('internal_voice_note_path', $payload);
            $newVoicePath = $hasVoiceKey
                ? $this->sanitizeVoiceNotePath($payload['internal_voice_note_path'])
                : $oldVoicePath;

            $updateData = [
                'customer_id' => $payload['customer_id'],
                'fulfillment_source' => $source,
                'sub_total' => $calc['sub_total'],
                'discount' => $calc['discount'],
                'mattress_price' => $calc['mattress_price'],
                'delivery_charge' => $calc['delivery_charge'],
                'is_free_delivery' => $resolvedFreeDelivery,
                'grand_total' => $calc['grand_total'],
                'advance_paid' => $calc['advance_paid'],
                'total_paid' => $calc['total_paid'],
                'due_amount' => $calc['due_amount'],
                'payment_status' => $calc['payment_status'],
                'expected_delivery_date' => $payload['expected_delivery_date'] ?? $locked->expected_delivery_date->toDateString(),
                'delivery_location' => $payload['delivery_location'] ?? $locked->delivery_location,
            ];

            if (array_key_exists('order_date', $payload) && filled($payload['order_date'])) {
                $updateData['order_date'] = Carbon::parse((string) $payload['order_date'])->toDateString();
            }

            if (array_key_exists('invoice_note', $payload)) {
                $updateData['invoice_note'] = filled($payload['invoice_note']) ? trim((string) $payload['invoice_note']) : null;
            }

            if (array_key_exists('quick_fill_extra_notes', $payload)) {
                $updateData['quick_fill_extra_notes'] = filled($payload['quick_fill_extra_notes']) ? trim((string) $payload['quick_fill_extra_notes']) : null;
            }

            if (array_key_exists('internal_note', $payload)) {
                $updateData['internal_note'] = filled($payload['internal_note']) ? trim((string) $payload['internal_note']) : null;
            }

            if ($hasVoiceKey) {
                $updateData['internal_voice_note_path'] = $newVoicePath;
                $updateData['internal_voice_note_mime'] = $newVoicePath !== null
                    ? ($payload['internal_voice_note_mime'] ?? $locked->internal_voice_note_mime)
                    : null;
                $updateData['internal_voice_note_duration_seconds'] = $newVoicePath !== null && isset($payload['internal_voice_note_duration_seconds'])
                    ? max(0, min(120, (int) $payload['internal_voice_note_duration_seconds']))
                    : ($newVoicePath !== null ? $locked->internal_voice_note_duration_seconds : null);
            }

            $locked->update($updateData);

            if ($hasVoiceKey && $oldVoicePath && $oldVoicePath !== $newVoicePath && Storage::disk('local')->exists($oldVoicePath)) {
                Storage::disk('local')->delete($oldVoicePath);
            }

            $locked->attachments()
                ->whereNotNull('order_item_id')
                ->whereIn('attachment_type', [
                    AttachmentType::ReferenceDesign->value,
                    AttachmentType::ProductSamplePhoto->value,
                    AttachmentType::ColorSamplePhoto->value,
                ])
                ->delete();

            $locked->items()->delete();
            $this->syncOrderItemsAndAttachments($locked, $payload['items'], $calc['items'], $salesManager);

            if (array_key_exists('reference_files', $payload)) {
                $existingPaths = $locked->attachments()
                    ->whereNull('order_item_id')
                    ->where('attachment_type', AttachmentType::ReferenceDesign->value)
                    ->pluck('file_url')
                    ->all();

                $desiredPaths = $payload['reference_files'] ?? [];

                $locked->attachments()
                    ->whereNull('order_item_id')
                    ->where('attachment_type', AttachmentType::ReferenceDesign->value)
                    ->whereNotIn('file_url', $desiredPaths)
                    ->delete();

                foreach (array_diff($desiredPaths, $existingPaths) as $newPath) {
                    $this->createAttachment($locked, null, AttachmentType::ReferenceDesign, $newPath, $salesManager);
                }
            }

            // Advance correction rule (Section 3D): keep payment_transactions advance row in sync before approval.
            $existingAdvance = $locked->paymentTransactions()
                ->where('transaction_type', TransactionType::Advance->value)
                ->first();

            if (bccomp($calc['advance_paid'], '0.00', 2) > 0 && $advanceMethod !== null) {
                if ($existingAdvance) {
                    $existingAdvance->update([
                        'collected_by_id' => $salesManager->id,
                        'amount' => $calc['advance_paid'],
                        'payment_method' => $advanceMethod,
                        'reference_note' => $payload['advance_reference_note'] ?? $existingAdvance->reference_note,
                    ]);
                } else {
                    PaymentTransaction::query()->create([
                        'order_id' => $locked->id,
                        'collected_by_id' => $salesManager->id,
                        'transaction_type' => TransactionType::Advance,
                        'amount' => $calc['advance_paid'],
                        'payment_method' => $advanceMethod,
                        'reference_note' => $payload['advance_reference_note'] ?? null,
                        'paid_at' => now(),
                    ]);
                }
            } elseif ($existingAdvance) {
                $existingAdvance->delete();
            }

            $this->activityLogger->log(
                'ORDER_UPDATED_PRE_APPROVAL',
                "Updated pre-approval order [{$locked->invoice_no}] (Grand Total: BDT {$locked->grand_total}, Advance: BDT {$locked->advance_paid}).",
                $salesManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['items', 'customer', 'paymentTransactions', 'attachments']);
        });
    }

    public function deleteOrderBeforeApproval(User $salesManager, Order $order): bool
    {
        if (! $salesManager->isRole(UserRole::SalesManager)) {
            throw new AuthorizationException('Only Sales Executive can delete orders before approval.');
        }

        if ((int) $order->sales_manager_id !== (int) $salesManager->id) {
            throw new AuthorizationException('You can only delete your own orders.');
        }

        return DB::transaction(function () use ($salesManager, $order): bool {
            $locked = Order::query()
                ->with(['attachments'])
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approved_at !== null || ! $locked->internal_status->isEditableBySales()) {
                throw new AuthorizationException('This order is already approved or locked and can no longer be deleted.');
            }

            $invoiceNo = $locked->invoice_no;
            $fromStatus = $locked->internal_status->value;

            foreach ($locked->attachments as $attachment) {
                if ($attachment->file_url && Storage::disk('local')->exists($attachment->file_url)) {
                    Storage::disk('local')->delete($attachment->file_url);
                }
            }

            if ($locked->internal_voice_note_path && Storage::disk('local')->exists($locked->internal_voice_note_path)) {
                Storage::disk('local')->delete($locked->internal_voice_note_path);
            }

            $locked->attachments()->delete();
            $locked->paymentTransactions()->delete();

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => $fromStatus,
                'to_status' => 'deleted_pre_approval',
                'changed_by_id' => $salesManager->id,
                'changed_by_role' => UserRole::SalesManager->value,
                'remarks' => 'Pre-approval order deleted by Sales Manager.',
            ]);

            $locked->delete();

            $this->activityLogger->log(
                'ORDER_DELETED_PRE_APPROVAL',
                "Deleted pre-approval order [{$invoiceNo}] before Showroom approval.",
                $salesManager,
                'order',
                $locked->id
            );

            return true;
        });
    }

    public function requestCorrection(User $showroomManager, Order $order, string $queryMessage): Order
    {
        if (! $showroomManager->isRole(UserRole::ShowroomManager)) {
            throw new AuthorizationException('Only Showroom Manager can request order corrections.');
        }

        if ($order->internal_status !== OrderStatus::PendingApproval) {
            throw new InvalidArgumentException('Corrections can only be requested while order is Pending Approval.');
        }

        $message = trim($queryMessage);
        if ($message === '') {
            throw new InvalidArgumentException('Correction query message is required.');
        }

        return DB::transaction(function () use ($showroomManager, $order, $message): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::PendingApproval) {
                throw new InvalidArgumentException('Corrections can only be requested while order is Pending Approval.');
            }

            $locked->update([
                'internal_status' => OrderStatus::CorrectionNeeded,
                'is_payment_verified' => false,
                'showroom_manager_id' => $showroomManager->id,
            ]);

            OrderRevision::query()->create([
                'order_id' => $locked->id,
                'sender_id' => $showroomManager->id,
                'sender_role' => UserRole::ShowroomManager->value,
                'message' => $message,
                'action_type' => RevisionActionType::Query,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::PendingApproval->value,
                'to_status' => OrderStatus::CorrectionNeeded->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => UserRole::ShowroomManager->value,
                'remarks' => $message,
            ]);

            $this->notificationService->notifyUser(
                $locked->salesManager,
                "Correction Requested: {$locked->invoice_no}",
                $message,
                'order',
                $locked->id
            );

            $this->activityLogger->log(
                'ORDER_CORRECTION_REQUESTED',
                "Requested correction for [{$locked->invoice_no}]: {$message}",
                $showroomManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($showroomManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['revisions', 'statusHistory']);
        });
    }

    public function resubmitOrder(User $salesManager, Order $order, string $replyMessage): Order
    {
        if (! $salesManager->isRole(UserRole::SalesManager)) {
            throw new AuthorizationException('Only Sales Executive can resubmit orders.');
        }

        if ((int) $order->sales_manager_id !== (int) $salesManager->id) {
            throw new AuthorizationException('You can only resubmit your own orders.');
        }

        if ($order->internal_status !== OrderStatus::CorrectionNeeded) {
            throw new InvalidArgumentException('Only orders in Correction Needed status can be resubmitted.');
        }

        $message = trim($replyMessage);
        if ($message === '') {
            throw new InvalidArgumentException('Reply message is required when resubmitting.');
        }

        return DB::transaction(function () use ($salesManager, $order, $message): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::CorrectionNeeded) {
                throw new InvalidArgumentException('Only orders in Correction Needed status can be resubmitted.');
            }

            $locked->update([
                'internal_status' => OrderStatus::PendingApproval,
                'is_payment_verified' => false,
            ]);

            OrderRevision::query()->create([
                'order_id' => $locked->id,
                'sender_id' => $salesManager->id,
                'sender_role' => UserRole::SalesManager->value,
                'message' => $message,
                'action_type' => RevisionActionType::Resubmit,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::CorrectionNeeded->value,
                'to_status' => OrderStatus::PendingApproval->value,
                'changed_by_id' => $salesManager->id,
                'changed_by_role' => UserRole::SalesManager->value,
                'remarks' => $message,
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $resubmitTarget = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->markEntityReadForUser($salesManager, 'order', $locked->id);

            $this->notificationService->notifyRole(
                UserRole::ShowroomManager,
                'Order Resubmitted',
                "{$resubmitTarget} - Resubmitted by {$salesManager->name}: {$message}",
                'order',
                $locked->id
            );

            $this->activityLogger->log(
                'ORDER_RESUBMITTED',
                "Resubmitted [{$locked->invoice_no}] for approval: {$message}",
                $salesManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['revisions', 'statusHistory']);
        });
    }

    public function verifyPayment(User $showroomManager, Order $order): Order
    {
        if (! $showroomManager->isRole(UserRole::ShowroomManager)) {
            throw new AuthorizationException('Only Showroom Manager can verify payments.');
        }

        if ($order->internal_status !== OrderStatus::PendingApproval) {
            throw new InvalidArgumentException('Payment can only be verified while order is Pending Approval.');
        }

        return DB::transaction(function () use ($showroomManager, $order): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::PendingApproval) {
                throw new InvalidArgumentException('Payment can only be verified while order is Pending Approval.');
            }

            $locked->update([
                'is_payment_verified' => true,
                'showroom_manager_id' => $showroomManager->id,
            ]);

            $this->activityLogger->log(
                'ORDER_PAYMENT_VERIFIED',
                "Verified advance payment (BDT {$locked->advance_paid}) for order [{$locked->invoice_no}].",
                $showroomManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh();
        });
    }

    public function approveOrder(
        User $showroomManager,
        Order $order,
        string $dateMode = 'current',
        ?string $customApprovalDate = null,
    ): Order {
        if (! $showroomManager->isRole(UserRole::ShowroomManager)) {
            throw new AuthorizationException('Only Showroom Manager can approve orders.');
        }

        if ($order->internal_status !== OrderStatus::PendingApproval) {
            throw new InvalidArgumentException('Only orders in Pending Approval status can be approved.');
        }

        if (bccomp((string) $order->advance_paid, '0.00', 2) > 0 && ! $order->is_payment_verified) {
            throw new InvalidArgumentException('Advance payment must be verified before approving this order.');
        }

        return DB::transaction(function () use ($showroomManager, $order, $dateMode, $customApprovalDate): Order {
            $locked = $this->lockOrderForUpdate($order->id, ['items']);

            if ($locked->internal_status !== OrderStatus::PendingApproval) {
                throw new InvalidArgumentException('Only orders in Pending Approval status can be approved.');
            }

            if (bccomp((string) $locked->advance_paid, '0.00', 2) > 0 && ! $locked->is_payment_verified) {
                throw new InvalidArgumentException('Advance payment must be verified before approving this order.');
            }

            $approvedAt = now();
            if ($dateMode === 'actual_order_date') {
                $targetDateStr = filled($customApprovalDate)
                    ? Carbon::parse((string) $customApprovalDate)->toDateString()
                    : ($locked->order_date?->toDateString() ?? ErpDate::toDhaka($locked->created_at)->toDateString());
                $dhakaTime = ErpDate::nowDhaka()->format('H:i:s');
                $approvedAt = Carbon::parse("{$targetDateStr} {$dhakaTime}", ErpDate::displayTimezone())->utc();
            }

            $approved = $this->executeApproval(
                $showroomManager,
                $locked,
                OrderStatus::PendingApproval->value,
                isDirectOrder: false,
                approvedAt: $approvedAt,
            );
            $order->refresh();

            return $approved;
        });
    }

    private function executeApproval(
        User $showroomManager,
        Order $order,
        ?string $fromStatus,
        bool $isDirectOrder = false,
        ?Carbon $approvedAt = null,
    ): Order {
        $order->loadMissing('items');

        if ($order->fulfillment_source === FulfillmentSource::ShowroomStock) {
            $neededByProduct = $order->items
                ->groupBy('product_id')
                ->map(fn ($group) => (int) $group->sum('quantity'));

            foreach ($neededByProduct as $productId => $qtyNeeded) {
                $stock = ShowroomStock::query()
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();

                $available = $stock?->available_qty ?? 0;
                if (! $stock || $available < $qtyNeeded) {
                    $modelName = $order->items->firstWhere('product_id', $productId)?->model_name_snapshot ?? "#{$productId}";

                    throw new InvalidArgumentException("Insufficient showroom stock for [{$modelName}]: available {$available}, required {$qtyNeeded}.");
                }

                $stock->update([
                    'available_qty' => $available - $qtyNeeded,
                ]);

                StockMovement::query()->create([
                    'item_type' => 'showroom_product',
                    'item_id' => $productId,
                    'movement_type' => StockMovementType::ShowroomSaleOut,
                    'quantity' => $qtyNeeded,
                    'reference_type' => 'order',
                    'reference_id' => $order->id,
                    'performed_by_id' => $showroomManager->id,
                    'notes' => "Deducted on approval of showroom-stock order {$order->invoice_no}.",
                ]);
            }

            $targetStatus = OrderStatus::ReadyToDelivery;
            $historyRemarks = $isDirectOrder
                ? 'Direct order created & approved by Showroom Manager (deducted from showroom stock, fast-tracked to Ready to Delivery).'
                : 'Approved and deducted from showroom stock (fast-track to Ready to Delivery).';
        } elseif ($order->fulfillment_source === FulfillmentSource::Readymade) {
            $targetStatus = OrderStatus::ReadyToDelivery;
            $historyRemarks = $isDirectOrder
                ? 'Direct Readymade order created & approved (no factory or showroom stock link).'
                : 'Readymade order approved (no factory or showroom stock link).';
        } else {
            $targetStatus = OrderStatus::OrderApproved;
            $historyRemarks = $isDirectOrder
                ? 'Direct order created & approved by Showroom Manager and routed to Factory.'
                : 'Order approved and routed to Factory.';
        }

        $resolvedApprovedAt = $approvedAt ?? now();

        $order->update([
            'internal_status' => $targetStatus,
            'showroom_manager_id' => $showroomManager->id,
            'approved_at' => $resolvedApprovedAt,
        ]);

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => $fromStatus,
            'to_status' => $targetStatus->value,
            'changed_by_id' => $showroomManager->id,
            'changed_by_role' => UserRole::ShowroomManager->value,
            'remarks' => $historyRemarks,
        ]);

        $this->dispatchInvoicePdf($order->id, AttachmentType::InvoicePdf, $showroomManager->id);

        $this->notificationService->markEntityReadForUser($showroomManager, 'order', $order->id);

        if ($order->fulfillment_source === FulfillmentSource::Factory) {
            $modelCodes = $order->items->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $jobTarget = $modelCodes !== '' ? $modelCodes : $order->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::FactoryManager,
                'New Production Order',
                "{$jobTarget} - Expected {$order->expected_delivery_date->format('d M Y')}",
                'order',
                $order->id
            );
        } elseif (! $isDirectOrder && $order->salesManager && ! $order->salesManager->isRole(UserRole::ShowroomManager)) {
            $modelCodes = $order->items->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $approvedTarget = $modelCodes !== '' ? $modelCodes : $order->invoice_no;
            $sourceName = $order->fulfillment_source->label();

            $this->notificationService->notifyUser(
                $order->salesManager,
                'Order Approved',
                "{$approvedTarget} - Approved ({$sourceName}) by {$showroomManager->name}",
                'order',
                $order->id
            );
        } else {
            $modelCodes = $order->items->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $approvedTarget = $modelCodes !== '' ? $modelCodes : $order->invoice_no;
            $sourceName = $order->fulfillment_source->label();

            $this->notificationService->notifyRole(
                UserRole::SuperAdmin,
                'Order Approved',
                "{$approvedTarget} - {$sourceName} order approved by {$showroomManager->name}",
                'order',
                $order->id
            );
        }

        $this->activityLogger->log(
            $isDirectOrder ? 'ORDER_CREATED_DIRECTLY_APPROVED' : 'ORDER_APPROVED',
            ($isDirectOrder ? 'Created & directly approved' : 'Approved')." order [{$order->invoice_no}] ({$order->fulfillment_source->value}) -> {$targetStatus->value}.",
            $showroomManager,
            'order',
            $order->id
        );

        return $order->fresh(['items', 'attachments', 'statusHistory']);
    }

    public function markWhatsappSent(User $showroomManager, Order $order): Order
    {
        if (! $showroomManager->isRole(UserRole::ShowroomManager)) {
            throw new AuthorizationException('Only Showroom Manager can dispatch invoices on WhatsApp.');
        }

        if (! $order->internal_status->isApprovedOrLater()) {
            throw new InvalidArgumentException('Invoice can only be dispatched on WhatsApp after approval.');
        }

        return DB::transaction(function () use ($showroomManager, $order): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if (! $locked->internal_status->isApprovedOrLater()) {
                throw new InvalidArgumentException('Invoice can only be dispatched on WhatsApp after approval.');
            }

            $locked->update([
                'whatsapp_sent_at' => now(),
            ]);

            $this->activityLogger->log(
                'WHATSAPP_INVOICE_SENT',
                "Recorded WhatsApp invoice dispatch for [{$locked->invoice_no}].",
                $showroomManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh();
        });
    }

    public function buildWhatsappInvoiceUrl(Order $order): string
    {
        return app(WhatsappMessageService::class)->buildUrlForOrder($order, 'invoice')
            ?? ('https://wa.me/?text='.rawurlencode(app(WhatsappMessageService::class)->buildMessageForOrder($order, 'invoice')));
    }

    public function markFactoryUnderstood(User $factoryManager, Order $order): Order
    {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can acknowledge understanding an order.');
        }

        return DB::transaction(function () use ($factoryManager, $order): Order {
            $locked = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->fulfillment_source !== FulfillmentSource::Factory || $locked->internal_status !== OrderStatus::OrderApproved) {
                throw new InvalidArgumentException('Only approved factory orders can be marked as understood.');
            }

            if ($locked->factory_understood_at !== null) {
                return $locked->fresh(['statusHistory']);
            }

            $locked->update([
                'factory_understood_at' => now(),
                'factory_understood_by_id' => $factoryManager->id,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::OrderApproved->value,
                'to_status' => OrderStatus::OrderApproved->value,
                'changed_by_id' => $factoryManager->id,
                'changed_by_role' => UserRole::FactoryManager->value,
                'remarks' => 'Factory Manager reviewed and understood the order (Production not started yet).',
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $target = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::ShowroomManager,
                'Order Understood',
                "{$target} - Understood by {$factoryManager->name} (Production not started yet)",
                'order',
                $locked->id
            );

            $locked->loadMissing('salesManager');
            if (
                $locked->salesManager
                && ! $locked->salesManager->isRole(UserRole::ShowroomManager)
                && ! $locked->salesManager->isRole(UserRole::SuperAdmin)
            ) {
                $this->notificationService->notifyUser(
                    $locked->salesManager,
                    'Order Understood',
                    "{$target} - Understood by {$factoryManager->name} (Production not started yet)",
                    'order',
                    $locked->id,
                    mirrorToSuperAdmin: false
                );
            }

            $this->activityLogger->log(
                'FACTORY_UNDERSTOOD',
                "Factory Manager understood [{$locked->invoice_no}] (Production not started yet).",
                $factoryManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($factoryManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['statusHistory']);
        });
    }

    public function confirmProduction(User $factoryManager, Order $order, ?string $karigorName = null): Order
    {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can confirm production.');
        }

        return DB::transaction(function () use ($factoryManager, $order, $karigorName): Order {
            $locked = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->fulfillment_source !== FulfillmentSource::Factory || $locked->internal_status !== OrderStatus::OrderApproved) {
                throw new InvalidArgumentException('Only approved factory orders can enter production.');
            }

            $karigor = filled($karigorName) ? trim($karigorName) : null;

            $locked->update([
                'internal_status' => OrderStatus::InProduction,
                'karigor_name' => $karigor,
                'factory_understood_at' => $locked->factory_understood_at ?? now(),
                'factory_understood_by_id' => $locked->factory_understood_by_id ?? $factoryManager->id,
                'production_started_at' => now(),
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::OrderApproved->value,
                'to_status' => OrderStatus::InProduction->value,
                'changed_by_id' => $factoryManager->id,
                'changed_by_role' => UserRole::FactoryManager->value,
                'remarks' => $karigor ? "Production started (Karigor: {$karigor})." : 'Production started.',
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $prodTarget = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::ShowroomManager,
                'Production Started',
                "{$prodTarget} - Production started by {$factoryManager->name}",
                'order',
                $locked->id
            );

            $locked->loadMissing('salesManager');
            if (
                $locked->salesManager
                && ! $locked->salesManager->isRole(UserRole::ShowroomManager)
                && ! $locked->salesManager->isRole(UserRole::SuperAdmin)
            ) {
                $this->notificationService->notifyUser(
                    $locked->salesManager,
                    'Production Started',
                    "{$prodTarget} - Production started by {$factoryManager->name}",
                    'order',
                    $locked->id,
                    mirrorToSuperAdmin: false
                );
            }

            $this->activityLogger->log(
                'PRODUCTION_STARTED',
                "Started production for [{$locked->invoice_no}]".($karigor ? " (Karigor: {$karigor})" : '').'.',
                $factoryManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($factoryManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['statusHistory']);
        });
    }

    /**
     * @param  array<int, string>  $rawPhotoPaths
     */
    public function markProductionDone(
        User $factoryManager,
        Order $order,
        array $rawPhotoPaths = [],
        bool $qcVerified = true,
        ?string $qcPhotoPath = null,
        ?string $qcNote = null,
        bool $requireQcEvidence = false,
    ): Order {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can mark production done.');
        }

        if ($order->fulfillment_source !== FulfillmentSource::Factory || $order->internal_status !== OrderStatus::InProduction) {
            throw new InvalidArgumentException('Only orders currently In Production can be marked Production Done.');
        }

        if (! $qcVerified) {
            throw new InvalidArgumentException('Please verify the Quality Check before marking Production Done.');
        }

        $cleanQcNote = filled($qcNote) ? trim((string) $qcNote) : null;
        $cleanQcPhoto = filled($qcPhotoPath) ? ltrim(str_replace('\\', '/', trim((string) $qcPhotoPath)), '/') : null;

        if ($requireQcEvidence && $cleanQcPhoto === null && $cleanQcNote === null) {
            throw new InvalidArgumentException('Please attach a product photo or enter a note before verifying QC.');
        }

        return DB::transaction(function () use ($factoryManager, $order, $rawPhotoPaths, $cleanQcPhoto, $cleanQcNote): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->fulfillment_source !== FulfillmentSource::Factory || $locked->internal_status !== OrderStatus::InProduction) {
                throw new InvalidArgumentException('Only orders currently In Production can be marked Production Done.');
            }

            foreach ($rawPhotoPaths as $path) {
                if (filled($path)) {
                    $this->createAttachment($locked, null, AttachmentType::RawProductionPhoto, $path, $factoryManager);
                }
            }

            if ($cleanQcPhoto !== null) {
                $this->createAttachment($locked, null, AttachmentType::RawProductionPhoto, $cleanQcPhoto, $factoryManager);
            }

            $now = now();
            $locked->update([
                'internal_status' => OrderStatus::ProductionDone,
                'production_done_at' => $now,
                'factory_qc_verified_at' => $now,
                'factory_qc_verified_by_id' => $factoryManager->id,
                'factory_qc_photo_path' => $cleanQcPhoto,
                'factory_qc_note' => $cleanQcNote,
            ]);

            $remarkParts = ['Factory Quality Check verified; moved to Production Done.'];
            if ($cleanQcNote !== null) {
                $remarkParts[] = "QC Note: {$cleanQcNote}";
            }
            if ($cleanQcPhoto !== null) {
                $remarkParts[] = '[QC Photo attached]';
            }

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::InProduction->value,
                'to_status' => OrderStatus::ProductionDone->value,
                'changed_by_id' => $factoryManager->id,
                'changed_by_role' => UserRole::FactoryManager->value,
                'remarks' => implode(' ', $remarkParts),
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $doneTarget = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::ShowroomManager,
                'Production Done',
                "{$doneTarget} - Quality Verified & ready for polish (by {$factoryManager->name})",
                'order',
                $locked->id
            );

            $locked->loadMissing('salesManager');
            if (
                $locked->salesManager
                && ! $locked->salesManager->isRole(UserRole::ShowroomManager)
                && ! $locked->salesManager->isRole(UserRole::SuperAdmin)
            ) {
                $this->notificationService->notifyUser(
                    $locked->salesManager,
                    'Production Done',
                    "{$doneTarget} - Quality Verified & ready for polish (by {$factoryManager->name})",
                    'order',
                    $locked->id,
                    mirrorToSuperAdmin: false
                );
            }

            $this->activityLogger->log(
                'PRODUCTION_DONE',
                "Verified Factory Quality Check and marked production done for [{$locked->invoice_no}].",
                $factoryManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($factoryManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['attachments', 'statusHistory']);
        });
    }

    /**
     * Standalone Factory QC Verify for Production Done orders not yet QC verified.
     * Requires at least one of product photo or note.
     */
    public function verifyFactoryQc(
        User $factoryManager,
        Order $order,
        ?string $qcPhotoPath = null,
        ?string $qcNote = null,
    ): Order {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can verify Factory QC.');
        }

        if ($order->fulfillment_source !== FulfillmentSource::Factory || $order->internal_status !== OrderStatus::ProductionDone) {
            throw new InvalidArgumentException('Factory QC Verify is only available on Production Done factory orders.');
        }

        if ($order->factory_qc_verified_at !== null) {
            throw new InvalidArgumentException('Factory QC is already verified for this order.');
        }

        $cleanQcNote = filled($qcNote) ? trim((string) $qcNote) : null;
        $cleanQcPhoto = filled($qcPhotoPath) ? ltrim(str_replace('\\', '/', trim((string) $qcPhotoPath)), '/') : null;

        if ($cleanQcPhoto === null && $cleanQcNote === null) {
            throw new InvalidArgumentException('Please attach a product photo or enter a note before verifying QC.');
        }

        return DB::transaction(function () use ($factoryManager, $order, $cleanQcPhoto, $cleanQcNote): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->factory_qc_verified_at !== null) {
                throw new InvalidArgumentException('Factory QC is already verified for this order.');
            }

            if ($cleanQcPhoto !== null) {
                $this->createAttachment($locked, null, AttachmentType::RawProductionPhoto, $cleanQcPhoto, $factoryManager);
            }

            $now = now();
            $locked->update([
                'factory_qc_verified_at' => $now,
                'factory_qc_verified_by_id' => $factoryManager->id,
                'factory_qc_photo_path' => $cleanQcPhoto,
                'factory_qc_note' => $cleanQcNote,
            ]);

            $remarkParts = ['Factory QC verified.'];
            if ($cleanQcNote !== null) {
                $remarkParts[] = "QC Note: {$cleanQcNote}";
            }
            if ($cleanQcPhoto !== null) {
                $remarkParts[] = '[QC Photo attached]';
            }

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => $locked->internal_status->value,
                'to_status' => $locked->internal_status->value,
                'changed_by_id' => $factoryManager->id,
                'changed_by_role' => UserRole::FactoryManager->value,
                'remarks' => implode(' ', $remarkParts),
            ]);

            $this->activityLogger->log(
                'FACTORY_QC_VERIFIED',
                "Verified Factory Quality Check for [{$locked->invoice_no}].",
                $factoryManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['attachments', 'statusHistory']);
        });
    }

    public function acknowledgeFactoryAlert(User $factoryManager, Order $order): Order
    {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can acknowledge factory alerts.');
        }

        return DB::transaction(function () use ($factoryManager, $order): Order {
            $locked = $this->lockOrderForUpdate($order->id);

            $locked->changeRequests()
                ->whereNull('factory_acknowledged_at')
                ->update([
                    'factory_acknowledged_by_id' => $factoryManager->id,
                    'factory_acknowledged_at' => now(),
                ]);

            if ($locked->internal_status === OrderStatus::Cancelled && $locked->stop_work_acknowledged_at === null) {
                $locked->update([
                    'stop_work_acknowledged_at' => now(),
                ]);
            }

            foreach (['order', 'change_request', 'servicing'] as $notifType) {
                $this->notificationService->markEntityReadForUser($factoryManager, $notifType, $locked->id);
            }

            $this->activityLogger->log(
                'FACTORY_ALERT_ACKNOWLEDGED',
                "Factory Manager acknowledged update/stop-work alert on [{$locked->invoice_no}].",
                $factoryManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['changeRequests']);
        });
    }

    public function startPolish(User $showroomManager, Order $order): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can start polish/finishing.');
        }

        if ($order->internal_status !== OrderStatus::ProductionDone) {
            throw new InvalidArgumentException('Polish can only start after Production Done.');
        }

        return DB::transaction(function () use ($showroomManager, $order): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::ProductionDone) {
                throw new InvalidArgumentException('Polish can only start after Production Done.');
            }

            $locked->update([
                'internal_status' => OrderStatus::PolishRunning,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::ProductionDone->value,
                'to_status' => OrderStatus::PolishRunning->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => $showroomManager->role->value,
                'remarks' => 'Received from factory; polish/burnish started.',
            ]);

            $this->activityLogger->log(
                'POLISH_STARTED',
                "Started polish/burnish for [{$locked->invoice_no}].",
                $showroomManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($showroomManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['statusHistory']);
        });
    }

    public function verifyShowroomQualityCheck(User $showroomManager, Order $order, bool $qcVerified = true): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can verify Showroom Quality Check.');
        }

        if ($order->internal_status !== OrderStatus::PolishRunning) {
            throw new InvalidArgumentException('Showroom Quality Check can only be completed while order is in Polish / Burnish Running.');
        }

        if (! $qcVerified) {
            throw new InvalidArgumentException('Please confirm the Quality Check verification checkbox.');
        }

        return DB::transaction(function () use ($showroomManager, $order): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::PolishRunning) {
                throw new InvalidArgumentException('Showroom Quality Check can only be completed while order is in Polish / Burnish Running.');
            }

            if ($locked->showroom_qc_verified_at !== null) {
                return $locked->fresh(['statusHistory']);
            }

            $locked->update([
                'showroom_qc_verified_at' => now(),
                'showroom_qc_verified_by_id' => $showroomManager->id,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::PolishRunning->value,
                'to_status' => OrderStatus::PolishRunning->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => $showroomManager->role->value,
                'remarks' => 'Showroom Quality Check verified after polish.',
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $target = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::SuperAdmin,
                'Showroom Quality Verified',
                "{$target} - Polish quality verified by {$showroomManager->name}",
                'order',
                $locked->id
            );

            $this->activityLogger->log(
                'SHOWROOM_QC_VERIFIED',
                "Verified Showroom Quality Check after polish for [{$locked->invoice_no}].",
                $showroomManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($showroomManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['statusHistory']);
        });
    }

    /**
     * @param  array<int, string>  $photoPaths
     */
    public function sendCustomerConfirmation(
        User $showroomManager,
        Order $order,
        array $photoPaths,
        ?string $customNote = null,
    ): Order {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can send customer confirmation.');
        }

        if ($order->internal_status !== OrderStatus::PolishRunning) {
            throw new InvalidArgumentException('Customer confirmation can only be sent during Polish / Burnish Running.');
        }

        $cleanPaths = array_values(array_filter(array_map(
            static fn ($p): string => trim((string) $p),
            $photoPaths
        )));

        if ($cleanPaths === []) {
            throw new InvalidArgumentException('Please upload at least one polished photo (Camera or Gallery).');
        }

        return DB::transaction(function () use ($showroomManager, $order, $cleanPaths, $customNote): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::PolishRunning) {
                throw new InvalidArgumentException('Customer confirmation can only be sent during Polish / Burnish Running.');
            }

            foreach ($cleanPaths as $path) {
                $this->createAttachment($locked, null, AttachmentType::PolishedConfirmationPhoto, $path, $showroomManager);
            }

            $locked->update([
                'customer_confirmation_sent_at' => now(),
                'customer_confirmation_sent_by_id' => $showroomManager->id,
            ]);

            $noteSuffix = filled($customNote) ? ' Note: '.trim((string) $customNote) : '';

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::PolishRunning->value,
                'to_status' => OrderStatus::PolishRunning->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => $showroomManager->role->value,
                'remarks' => 'Customer polish confirmation prepared with '.count($cleanPaths).' photo(s).'.$noteSuffix,
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $target = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::SuperAdmin,
                'Customer Confirmation Sent',
                "{$target} - Polished photos prepared for customer WhatsApp confirmation by {$showroomManager->name}",
                'order',
                $locked->id
            );

            $this->activityLogger->log(
                'CUSTOMER_CONFIRMATION_SENT',
                "Prepared customer WhatsApp confirmation for [{$locked->invoice_no}] with ".count($cleanPaths).' polished photo(s).',
                $showroomManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['attachments', 'statusHistory']);
        });
    }

    public function buildWhatsappConfirmationUrl(Order $order, ?string $customNote = null): string
    {
        return app(WhatsappMessageService::class)->buildUrlForOrder($order, 'polish_confirmation', 'primary', $customNote)
            ?? ('https://wa.me/?text='.rawurlencode(app(WhatsappMessageService::class)->buildMessageForOrder($order, 'polish_confirmation', $customNote)));
    }

    public function markReadyToDelivery(User $showroomManager, Order $order): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can mark orders ready to deliver.');
        }

        if ($order->internal_status !== OrderStatus::PolishRunning) {
            throw new InvalidArgumentException('Only orders in Polish / Burnish Running can be marked Ready to Deliver.');
        }

        return DB::transaction(function () use ($showroomManager, $order): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::PolishRunning) {
                throw new InvalidArgumentException('Only orders in Polish / Burnish Running can be marked Ready to Deliver.');
            }

            if ($locked->showroom_qc_verified_at === null) {
                throw new InvalidArgumentException('Please complete Showroom Quality Check before marking Ready to Deliver.');
            }

            $locked->update([
                'internal_status' => OrderStatus::ReadyToDelivery,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::PolishRunning->value,
                'to_status' => OrderStatus::ReadyToDelivery->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => $showroomManager->role->value,
                'remarks' => 'Finishing & Showroom QC completed. Marked Ready to Deliver.',
            ]);

            $modelCodes = $locked->items()->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
            $readyTarget = $modelCodes !== '' ? $modelCodes : $locked->invoice_no;

            $this->notificationService->notifyRole(
                UserRole::SuperAdmin,
                'Ready to Deliver',
                "{$readyTarget} - Marked Ready to Deliver by {$showroomManager->name}",
                'order',
                $locked->id
            );

            $this->activityLogger->log(
                'ORDER_READY_FOR_DELIVERY',
                "Marked [{$locked->invoice_no}] as Ready to Deliver.",
                $showroomManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($showroomManager, 'order', $locked->id);

            $order->refresh();

            return $locked->fresh(['statusHistory']);
        });
    }

    public function buildWhatsappReadyUrl(Order $order): string
    {
        return app(WhatsappMessageService::class)->buildUrlForOrder($order, 'ready_to_deliver')
            ?? ('https://wa.me/?text='.rawurlencode(app(WhatsappMessageService::class)->buildMessageForOrder($order, 'ready_to_deliver')));
    }

    public function collectPreDeliveryDue(
        User $showroomManager,
        Order $order,
        int|float|string $amount,
        PaymentMethod|string $method,
        ?string $referenceNote = null,
    ): Order {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can collect due payments.');
        }

        if (! $order->internal_status->isApprovedOrLater()
            || in_array($order->internal_status, [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::ServicingRequired], true)) {
            throw new InvalidArgumentException('Pre-delivery due collection is only allowed on approved, undelivered, active orders.');
        }

        $amountDec = $this->calculator->toMoney($amount, 'Collection amount');
        if (bccomp($amountDec, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Collection amount must be greater than zero.');
        }

        $paymentMethod = $method instanceof PaymentMethod ? $method : PaymentMethod::from((string) $method);

        return DB::transaction(function () use ($showroomManager, $order, $amountDec, $paymentMethod, $referenceNote): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (bccomp($amountDec, (string) $locked->due_amount, 2) > 0) {
                throw new InvalidArgumentException("Collection amount (BDT {$amountDec}) cannot exceed remaining due (BDT {$locked->due_amount}).");
            }

            PaymentTransaction::query()->create([
                'order_id' => $locked->id,
                'collected_by_id' => $showroomManager->id,
                'transaction_type' => TransactionType::DueCollection,
                'amount' => $amountDec,
                'payment_method' => $paymentMethod,
                'reference_note' => $referenceNote,
                'paid_at' => now(),
            ]);

            $newTotalPaid = bcadd((string) $locked->total_paid, $amountDec, 2);
            $newDue = bcsub((string) $locked->grand_total, $newTotalPaid, 2);
            $newStatus = $this->calculator->derivePaymentStatus((string) $locked->grand_total, $newTotalPaid);

            $updates = [
                'total_paid' => $newTotalPaid,
                'due_amount' => $newDue,
                'payment_status' => $newStatus,
            ];

            if ($newStatus === PaymentStatus::AllPaid) {
                $updates['all_paid_invoice_generated_at'] = now();
            }

            $locked->update($updates);

            if ($newStatus === PaymentStatus::AllPaid) {
                $this->dispatchInvoicePdf($locked->id, AttachmentType::AllPaidInvoicePdf, $showroomManager->id);
            }

            $this->activityLogger->log(
                'DUE_COLLECTED',
                "Collected pre-delivery due BDT {$amountDec} ({$paymentMethod->value}) for [{$locked->invoice_no}]. Remaining due: BDT {$newDue}.",
                $showroomManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($showroomManager, 'order', $locked->id);

            return $locked->fresh(['paymentTransactions', 'attachments']);
        });
    }

    /**
     * @param  array{
     *     delivery_method: string|DeliveryMethod,
     *     driver_name?: string|null,
     *     driver_phone?: string|null,
     *     vehicle_no?: string|null,
     *     receiver_name?: string|null,
     *     receiver_phone?: string|null,
     *     delivery_notes?: string|null,
     *     due_payment_method?: string|PaymentMethod|null,
     *     due_reference_note?: string|null,
     *     full_due_confirmed?: bool
     * }  $payload
     */
    public function markDelivered(User $showroomManager, Order $order, array $payload = []): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can mark orders as delivered.');
        }

        if ($order->internal_status !== OrderStatus::ReadyToDelivery) {
            throw new InvalidArgumentException('Only orders in Ready to Deliver status can be marked Delivered.');
        }

        $methodInput = $payload['delivery_method'] ?? DeliveryMethod::CompanyVan->value;
        $deliveryMethod = $methodInput instanceof DeliveryMethod
            ? $methodInput
            : DeliveryMethod::from((string) $methodInput);

        return DB::transaction(function () use ($showroomManager, $order, $payload, $deliveryMethod): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $remainingDue = (string) $locked->due_amount;
            $hasDue = bccomp($remainingDue, '0.00', 2) > 0;

            $dueCollected = '0.00';
            $dueMethodValue = 'none';
            $now = now();

            if ($hasDue) {
                if (empty($payload['full_due_confirmed'])) {
                    throw new InvalidArgumentException("You must confirm receiving full remaining BDT {$remainingDue} before marking Delivered.");
                }

                $rawMethod = $payload['due_payment_method'] ?? null;
                if (! $rawMethod) {
                    throw new InvalidArgumentException('Payment method is required when settling remaining due on delivery.');
                }

                $dueMethod = $rawMethod instanceof PaymentMethod ? $rawMethod : PaymentMethod::from((string) $rawMethod);

                PaymentTransaction::query()->create([
                    'order_id' => $locked->id,
                    'collected_by_id' => $showroomManager->id,
                    'transaction_type' => TransactionType::DueCollection,
                    'amount' => $remainingDue,
                    'payment_method' => $dueMethod,
                    'reference_note' => $payload['due_reference_note'] ?? 'Full due settled on delivery',
                    'paid_at' => $now,
                ]);

                $dueCollected = $remainingDue;
                $dueMethodValue = $dueMethod->value;

                $locked->update([
                    'total_paid' => $locked->grand_total,
                    'due_amount' => '0.00',
                    'payment_status' => PaymentStatus::AllPaid,
                    'internal_status' => OrderStatus::Delivered,
                    'delivered_at' => $now,
                    'all_paid_invoice_generated_at' => $now,
                ]);

                $this->dispatchInvoicePdf($locked->id, AttachmentType::AllPaidInvoicePdf, $showroomManager->id);
            } else {
                $updates = [
                    'internal_status' => OrderStatus::Delivered,
                    'delivered_at' => $now,
                ];

                if ($locked->all_paid_invoice_generated_at === null) {
                    $updates['all_paid_invoice_generated_at'] = $now;
                }

                $locked->update($updates);

                $hasAllPaidPdf = $locked->attachments()
                    ->where('attachment_type', AttachmentType::AllPaidInvoicePdf->value)
                    ->exists();

                if (! $hasAllPaidPdf) {
                    $this->dispatchInvoicePdf($locked->id, AttachmentType::AllPaidInvoicePdf, $showroomManager->id);
                }
            }

            DeliveryRecord::query()->create([
                'order_id' => $locked->id,
                'recorded_by_id' => $showroomManager->id,
                'delivery_method' => $deliveryMethod->value,
                'driver_name' => $payload['driver_name'] ?? null,
                'driver_phone' => $payload['driver_phone'] ?? null,
                'vehicle_no' => $payload['vehicle_no'] ?? null,
                'receiver_name' => $payload['receiver_name'] ?? null,
                'receiver_phone' => $payload['receiver_phone'] ?? null,
                'due_collected_on_delivery' => $dueCollected,
                'due_payment_method' => $dueMethodValue,
                'delivery_notes' => $payload['delivery_notes'] ?? null,
                'delivered_at' => $now,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::ReadyToDelivery->value,
                'to_status' => OrderStatus::Delivered->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => $showroomManager->role->value,
                'remarks' => $hasDue
                    ? "Delivered via {$deliveryMethod->label()}. Settled remaining due BDT {$dueCollected} ({$dueMethodValue})."
                    : "Delivered via {$deliveryMethod->label()}. No remaining due.",
            ]);

            $this->activityLogger->log(
                'ORDER_DELIVERED',
                "Delivered order [{$locked->invoice_no}] via {$deliveryMethod->value}. Due collected: BDT {$dueCollected}.",
                $showroomManager,
                'order',
                $locked->id
            );

            $this->notificationService->markEntityReadForUser($showroomManager, 'order', $locked->id);

            return $locked->fresh(['deliveryRecord', 'paymentTransactions', 'attachments', 'statusHistory']);
        });
    }

    public function cancelOrder(
        User $actor,
        Order $order,
        string $reason,
        ?bool $unverifiedAdvanceReceived = null,
    ): Order {
        if (! in_array($actor->role, [UserRole::ShowroomManager, UserRole::Admin, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager, Admin, or Super Admin can cancel orders.');
        }

        if (in_array($order->internal_status, [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::ServicingRequired], true)) {
            throw new InvalidArgumentException('Delivered, already cancelled, or servicing orders cannot be cancelled.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Cancellation reason is required.');
        }

        return DB::transaction(function () use ($actor, $order, $trimmedReason, $unverifiedAdvanceReceived): Order {
            $locked = Order::query()->with(['items', 'paymentTransactions'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $previousStatus = $locked->internal_status;
            $totalPaid = (string) $locked->total_paid;

            $newPaymentStatus = PaymentStatus::Unpaid;
            $newAdvancePaid = (string) $locked->advance_paid;
            $newTotalPaid = $totalPaid;
            $newVerified = $locked->is_payment_verified;

            if (bccomp($totalPaid, '0.00', 2) <= 0) {
                $newPaymentStatus = PaymentStatus::Unpaid;
            } elseif ($locked->is_payment_verified) {
                PaymentTransaction::query()->create([
                    'order_id' => $locked->id,
                    'collected_by_id' => $actor->id,
                    'transaction_type' => TransactionType::Forfeit,
                    'amount' => $totalPaid,
                    'payment_method' => PaymentMethod::Cash,
                    'reference_note' => 'Forfeited on cancellation (marker only)',
                    'paid_at' => now(),
                ]);
                $newPaymentStatus = PaymentStatus::Forfeited;
            } else {
                if ($unverifiedAdvanceReceived === null) {
                    throw new InvalidArgumentException('Please confirm whether the unverified advance was actually received (Yes/No).');
                }

                if ($unverifiedAdvanceReceived) {
                    $newVerified = true;
                    PaymentTransaction::query()->create([
                        'order_id' => $locked->id,
                        'collected_by_id' => $actor->id,
                        'transaction_type' => TransactionType::Forfeit,
                        'amount' => $totalPaid,
                        'payment_method' => PaymentMethod::Cash,
                        'reference_note' => 'Verified and forfeited on cancellation (marker only)',
                        'paid_at' => now(),
                    ]);
                    $newPaymentStatus = PaymentStatus::Forfeited;
                } else {
                    $locked->paymentTransactions()
                        ->where('transaction_type', TransactionType::Advance->value)
                        ->update(['reference_note' => 'Not received (cancelled)']);

                    $newAdvancePaid = '0.00';
                    $newTotalPaid = '0.00';
                    $newVerified = false;
                    $newPaymentStatus = PaymentStatus::Unpaid;
                }
            }

            // Restore showroom stock if stock was already deducted at approval
            if ($locked->fulfillment_source === FulfillmentSource::ShowroomStock && $locked->approved_at !== null) {
                $byProduct = $locked->items->groupBy('product_id')->map(fn ($g) => (int) $g->sum('quantity'));
                foreach ($byProduct as $productId => $qtyToRestore) {
                    $stock = ShowroomStock::query()->where('product_id', $productId)->lockForUpdate()->first();
                    if ($stock) {
                        $stock->update(['available_qty' => $stock->available_qty + $qtyToRestore]);
                    } else {
                        ShowroomStock::query()->create([
                            'product_id' => $productId,
                            'available_qty' => $qtyToRestore,
                            'display_qty' => 0,
                        ]);
                    }

                    StockMovement::query()->create([
                        'item_type' => 'showroom_product',
                        'item_id' => $productId,
                        'movement_type' => StockMovementType::ShowroomIn,
                        'quantity' => $qtyToRestore,
                        'reference_type' => 'order_cancellation',
                        'reference_id' => $locked->id,
                        'performed_by_id' => $actor->id,
                        'notes' => "Restored stock on cancellation of {$locked->invoice_no}.",
                    ]);
                }
            }

            $locked->update([
                'internal_status' => OrderStatus::Cancelled,
                'cancellation_reason' => $trimmedReason,
                'cancelled_from_status' => $previousStatus->value,
                'advance_paid' => $newAdvancePaid,
                'total_paid' => $newTotalPaid,
                'due_amount' => '0.00',
                'is_payment_verified' => $newVerified,
                'payment_status' => $newPaymentStatus,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => $previousStatus->value,
                'to_status' => OrderStatus::Cancelled->value,
                'changed_by_id' => $actor->id,
                'changed_by_role' => $actor->role->value,
                'remarks' => "Cancelled: {$trimmedReason} (Payment status: {$newPaymentStatus->value}).",
            ]);

            $this->notificationService->markEntityReadForUser($actor, 'order', $locked->id);

            // Factory alerts (Section 3A)
            if ($locked->fulfillment_source === FulfillmentSource::Factory && $locked->approved_at !== null) {
                if ($previousStatus === OrderStatus::OrderApproved) {
                    $this->notificationService->notifyRole(
                        UserRole::FactoryManager,
                        "Order Cancelled: {$locked->invoice_no}",
                        "Order {$locked->invoice_no} was cancelled before production started. Reason: {$trimmedReason}",
                        'order',
                        $locked->id,
                        mirrorToSuperAdmin: false
                    );
                } else {
                    $this->notificationService->notifyRole(
                        UserRole::FactoryManager,
                        "STOP-WORK ALERT: {$locked->invoice_no}",
                        "Order {$locked->invoice_no} was CANCELLED mid-production! Stop work immediately and return unused materials to store. Reason: {$trimmedReason}",
                        'order',
                        $locked->id,
                        mirrorToSuperAdmin: false
                    );
                }
            }

            // Notify Super Admin and Admin on every cancellation
            foreach ([UserRole::SuperAdmin, UserRole::Admin] as $notifyRole) {
                $this->notificationService->notifyRole(
                    $notifyRole,
                    "Order Cancelled: {$locked->invoice_no}",
                    "Cancelled by {$actor->name} ({$actor->role->label()}). Reason: {$trimmedReason}. Payment status: {$newPaymentStatus->label()}.",
                    'order',
                    $locked->id,
                    mirrorToSuperAdmin: false
                );
            }

            $this->activityLogger->log(
                'ORDER_CANCELLED',
                "Cancelled [{$locked->invoice_no}] from {$previousStatus->value}. Reason: {$trimmedReason}. Payment status: {$newPaymentStatus->value}.",
                $actor,
                'order',
                $locked->id
            );

            return $locked->fresh(['paymentTransactions', 'statusHistory']);
        });
    }

    /**
     * Post-approval edit by Showroom Manager (Section 3B).
     *
     * @param  array{
     *     change_reason: string,
     *     expected_delivery_date: string,
     *     delivery_location?: string|null,
     *     discount?: int|float|string,
     *     delivery_charge?: int|float|string,
     *     items?: array<int, array<string, mixed>>
     * }  $payload
     */
    public function editApprovedOrder(User $showroomManager, Order $order, array $payload): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can edit approved orders.');
        }

        if (! $order->internal_status->isApprovedOrLater()
            || in_array($order->internal_status, [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::ServicingRequired], true)) {
            throw new InvalidArgumentException('Approved edits are not allowed on unapproved, delivered, cancelled, or servicing orders.');
        }

        $reason = trim((string) ($payload['change_reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Change reason is required.');
        }

        return DB::transaction(function () use ($showroomManager, $order, $payload, $reason): Order {
            $locked = Order::query()->with(['items', 'customer'])->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $customer = $locked->customer;
            $oldCustomerSnapshot = $customer ? [
                'full_name' => $customer->full_name,
                'primary_phone' => $customer->primary_phone,
                'alt_phone' => $customer->alt_phone,
            ] : null;

            if ($customer && (
                array_key_exists('customer_full_name', $payload)
                || array_key_exists('customer_primary_phone', $payload)
                || array_key_exists('customer_alt_phone', $payload)
            )) {
                $newName = array_key_exists('customer_full_name', $payload)
                    ? trim((string) $payload['customer_full_name'])
                    : (string) $customer->full_name;
                if ($newName === '') {
                    throw new InvalidArgumentException('Customer name cannot be empty.');
                }

                $newPrimary = array_key_exists('customer_primary_phone', $payload)
                    ? BangladeshPhone::dehydrate(is_scalar($payload['customer_primary_phone']) ? (string) $payload['customer_primary_phone'] : null)
                    : (string) $customer->primary_phone;
                if (! filled($newPrimary) || ! BangladeshPhone::isValid($newPrimary)) {
                    throw new InvalidArgumentException('Please enter a valid 11-digit Bangladesh primary phone number.');
                }
                if (Customer::query()->where('primary_phone', $newPrimary)->where('id', '!=', $customer->id)->exists()) {
                    throw new InvalidArgumentException("Phone number [{$newPrimary}] is already registered to another customer.");
                }

                $newAlt = array_key_exists('customer_alt_phone', $payload)
                    ? BangladeshPhone::dehydrate(is_scalar($payload['customer_alt_phone']) ? (string) $payload['customer_alt_phone'] : null)
                    : $customer->alt_phone;
                if (filled($newAlt) && ! BangladeshPhone::isValid($newAlt)) {
                    throw new InvalidArgumentException('Please enter a valid 11-digit Bangladesh secondary phone number.');
                }

                $customerChanged = $newName !== (string) $customer->full_name
                    || $newPrimary !== (string) $customer->primary_phone
                    || (string) ($newAlt ?? '') !== (string) ($customer->alt_phone ?? '');

                if ($customerChanged) {
                    $customer->update([
                        'full_name' => $newName,
                        'primary_phone' => $newPrimary,
                        'alt_phone' => filled($newAlt) ? $newAlt : null,
                        'edit_count' => ((int) ($customer->edit_count ?? 0)) + 1,
                        'last_edited_at' => now(),
                        'last_edited_by_id' => $showroomManager->id,
                    ]);
                }
            }

            $oldPayload = [
                'customer' => $oldCustomerSnapshot,
                'expected_delivery_date' => $locked->expected_delivery_date->toDateString(),
                'sub_total' => $locked->sub_total,
                'discount' => $locked->discount,
                'mattress_price' => $locked->mattress_price,
                'delivery_charge' => $locked->delivery_charge,
                'grand_total' => $locked->grand_total,
                'items' => $locked->items->map(fn ($i) => [
                    'product_id' => $i->product_id,
                    'model_code' => $i->model_code_snapshot,
                    'quantity' => $i->quantity,
                    'unit_price' => $i->unit_price,
                    'wood_type' => $i->wood_type,
                    'polish_color' => $i->polish_color,
                    'size_type' => $i->size_type,
                    'custom_size' => $i->custom_size,
                    'custom_notes' => $i->custom_notes,
                ])->all(),
            ];

            if ($locked->fulfillment_source === FulfillmentSource::ShowroomStock) {
                // Showroom-stock orders: model, quantity, and prices cannot change; only expected_delivery_date and item notes.
                $rawIncomingItems = array_values($payload['items'] ?? []);
                $incomingByItemId = [];
                foreach ($rawIncomingItems as $rawItem) {
                    if (! empty($rawItem['order_item_id'])) {
                        $incomingByItemId[(int) $rawItem['order_item_id']] = $rawItem;
                    }
                }

                $itemsInput = $locked->items->map(function ($existing, $idx) use ($incomingByItemId, $rawIncomingItems): array {
                    $incoming = $incomingByItemId[$existing->id] ?? ($rawIncomingItems[$idx] ?? []);

                    return [
                        'order_item_id' => $existing->id,
                        'product_id' => $existing->product_id,
                        'quantity' => $existing->quantity,
                        'unit_price' => $existing->unit_price,
                        'wood_type' => $existing->wood_type,
                        'polish_color' => $existing->polish_color,
                        'size_type' => $existing->size_type,
                        'custom_size' => $existing->custom_size,
                        'custom_notes' => $incoming['custom_notes'] ?? $existing->custom_notes,
                    ];
                })->all();

                $discount = $locked->discount;
                $mattressPrice = $locked->mattress_price;
                $isFreeDelivery = array_key_exists('is_free_delivery', $payload)
                    ? (bool) $payload['is_free_delivery']
                    : (bool) $locked->is_free_delivery;
                $deliveryCharge = $isFreeDelivery
                    ? '0'
                    : (array_key_exists('delivery_charge', $payload)
                        ? (filled($payload['delivery_charge']) ? $payload['delivery_charge'] : '0')
                        : $locked->delivery_charge);
            } else {
                $itemsInput = $payload['items'] ?? $oldPayload['items'];
                $discount = $payload['discount'] ?? $locked->discount;
                $mattressPrice = $payload['mattress_price'] ?? $locked->mattress_price;
                $isFreeDelivery = array_key_exists('is_free_delivery', $payload)
                    ? (bool) $payload['is_free_delivery']
                    : (bool) $locked->is_free_delivery;
                $deliveryCharge = $isFreeDelivery
                    ? '0'
                    : (array_key_exists('delivery_charge', $payload)
                        ? (filled($payload['delivery_charge']) ? $payload['delivery_charge'] : '0')
                        : $locked->delivery_charge);
            }

            $calc = $this->calculator->calculate(
                $itemsInput,
                $discount,
                $deliveryCharge,
                '0',
                '0',
                false,
                $mattressPrice
            );

            $newGrandTotal = $calc['grand_total'];
            $totalPaid = (string) $locked->total_paid;

            // Payment floor rule (Section 3B): refunds are not supported.
            if (bccomp($newGrandTotal, $totalPaid, 2) < 0) {
                throw new InvalidArgumentException("New grand total (BDT {$newGrandTotal}) cannot be lower than already paid amount (BDT {$totalPaid}).");
            }

            $newDue = bcsub($newGrandTotal, $totalPaid, 2);
            $newPaymentStatus = $this->calculator->derivePaymentStatus($newGrandTotal, $totalPaid);
            $priceDelta = bcsub($newGrandTotal, (string) $locked->grand_total, 2);
            $newRevisionNo = $locked->revision_no + 1;

            if ($locked->fulfillment_source === FulfillmentSource::Factory) {
                $this->syncEditedFactoryItems($locked, $itemsInput, $calc['items'], $showroomManager);
            } else {
                foreach ($locked->items as $idx => $existingItem) {
                    $existingItem->update([
                        'custom_notes' => $itemsInput[$idx]['custom_notes'] ?? $existingItem->custom_notes,
                    ]);
                }
            }

            $locked->update([
                'revision_no' => $newRevisionNo,
                'sub_total' => $calc['sub_total'],
                'discount' => $calc['discount'],
                'mattress_price' => $calc['mattress_price'],
                'delivery_charge' => $calc['delivery_charge'],
                'is_free_delivery' => $isFreeDelivery,
                'grand_total' => $newGrandTotal,
                'due_amount' => $newDue,
                'payment_status' => $newPaymentStatus,
                'expected_delivery_date' => $payload['expected_delivery_date'] ?? $locked->expected_delivery_date->toDateString(),
                'delivery_location' => $payload['delivery_location'] ?? $locked->delivery_location,
            ]);

            $fresh = $locked->fresh(['items', 'customer', 'paymentTransactions']);

            $newPayload = [
                'expected_delivery_date' => $fresh->expected_delivery_date->toDateString(),
                'sub_total' => $fresh->sub_total,
                'discount' => $fresh->discount,
                'mattress_price' => $fresh->mattress_price,
                'delivery_charge' => $fresh->delivery_charge,
                'grand_total' => $fresh->grand_total,
                'items' => $fresh->items->map(fn ($i) => [
                    'product_id' => $i->product_id,
                    'model_code' => $i->model_code_snapshot,
                    'quantity' => $i->quantity,
                    'unit_price' => $i->unit_price,
                    'wood_type' => $i->wood_type,
                    'polish_color' => $i->polish_color,
                    'size_type' => $i->size_type,
                    'custom_size' => $i->custom_size,
                    'custom_notes' => $i->custom_notes,
                ])->all(),
            ];

            $changeSummary = "Revision R{$newRevisionNo}: Grand Total BDT {$oldPayload['grand_total']} -> BDT {$newGrandTotal}; Delivery {$oldPayload['expected_delivery_date']} -> {$newPayload['expected_delivery_date']}.";

            OrderChangeRequest::query()->create([
                'order_id' => $locked->id,
                'requested_by_id' => $showroomManager->id,
                'change_type' => $locked->fulfillment_source === FulfillmentSource::Factory ? 'factory_order_edit' : 'showroom_order_edit',
                'change_reason' => $reason,
                'change_summary' => $changeSummary,
                'old_payload' => $oldPayload,
                'new_payload' => $newPayload,
                'price_delta' => $priceDelta,
                'new_delivery_date' => $payload['expected_delivery_date'] ?? $locked->expected_delivery_date->toDateString(),
            ]);

            $this->dispatchInvoicePdf($locked->id, AttachmentType::RevisedInvoicePdf, $showroomManager->id);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => $locked->internal_status->value,
                'to_status' => $locked->internal_status->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => UserRole::ShowroomManager->value,
                'remarks' => "Approved Order Edited (R{$newRevisionNo}): {$reason}",
            ]);

            if ($locked->fulfillment_source === FulfillmentSource::Factory) {
                $this->notificationService->notifyRole(
                    UserRole::FactoryManager,
                    "Order Updated (R{$newRevisionNo}): {$locked->invoice_no}",
                    "{$changeSummary} Reason: {$reason}",
                    'change_request',
                    $locked->id
                );
            }

            $this->activityLogger->log(
                'APPROVED_ORDER_EDITED',
                "Edited approved order [{$locked->invoice_no}] (R{$newRevisionNo}): {$reason}",
                $showroomManager,
                'order',
                $locked->id
            );

            return $fresh->load(['changeRequests', 'attachments', 'statusHistory']);
        });
    }

    /**
     * @param  array{
     *     issue_details: string,
     *     servicing_cost?: int|float|string,
     *     issue_photos?: array<int, string>,
     *     notify_factory?: bool
     * }  $payload
     */
    public function openServicingTicket(User $showroomManager, Order $order, array $payload): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can open servicing tickets.');
        }

        if ($order->internal_status !== OrderStatus::Delivered) {
            throw new InvalidArgumentException('Servicing tickets can only be opened for Delivered orders.');
        }

        $details = trim((string) ($payload['issue_details'] ?? ''));
        if ($details === '') {
            throw new InvalidArgumentException('Issue details are required.');
        }

        $costDec = $this->calculator->toMoney($payload['servicing_cost'] ?? '0', 'Servicing cost');

        return DB::transaction(function () use ($showroomManager, $order, $payload, $details, $costDec): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::Delivered) {
                throw new InvalidArgumentException('Servicing tickets can only be opened for Delivered orders.');
            }

            ServicingTicket::query()->create([
                'order_id' => $locked->id,
                'created_by_id' => $showroomManager->id,
                'issue_details' => $details,
                'servicing_cost' => $costDec,
                'status' => ServicingTicketStatus::Required,
            ]);

            foreach ($payload['issue_photos'] ?? [] as $photo) {
                $this->createAttachment($locked, null, AttachmentType::ServicingIssuePhoto, $photo, $showroomManager);
            }

            $locked->update([
                'internal_status' => OrderStatus::ServicingRequired,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::Delivered->value,
                'to_status' => OrderStatus::ServicingRequired->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => UserRole::ShowroomManager->value,
                'remarks' => "Servicing required: {$details}",
            ]);

            if (! empty($payload['notify_factory'])) {
                $this->notificationService->notifyRole(
                    UserRole::FactoryManager,
                    "Servicing Alert: {$locked->invoice_no}",
                    "Post-delivery servicing requested for {$locked->invoice_no}: {$details}",
                    'servicing',
                    $locked->id
                );
            }

            $this->activityLogger->log(
                'SERVICING_OPENED',
                "Opened servicing ticket on [{$locked->invoice_no}] (Cost: BDT {$costDec}): {$details}",
                $showroomManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['servicingTickets', 'attachments', 'statusHistory']);
        });
    }

    public function completeServicingTicket(User $showroomManager, Order $order, ?string $resolutionNotes = null): Order
    {
        if (! in_array($showroomManager->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            throw new AuthorizationException('Only Showroom Manager or Super Admin can mark servicing done.');
        }

        if ($order->internal_status !== OrderStatus::ServicingRequired) {
            throw new InvalidArgumentException('Only orders in Servicing Required status can be marked Servicing Done.');
        }

        return DB::transaction(function () use ($showroomManager, $order, $resolutionNotes): Order {
            $locked = $this->lockOrderForUpdate($order->id);
            if ($locked->internal_status !== OrderStatus::ServicingRequired) {
                throw new InvalidArgumentException('Only orders in Servicing Required status can be marked Servicing Done.');
            }

            $locked->servicingTickets()
                ->where('status', ServicingTicketStatus::Required->value)
                ->update([
                    'status' => ServicingTicketStatus::Done->value,
                    'resolved_by_id' => $showroomManager->id,
                    'resolved_at' => now(),
                ]);

            $locked->update([
                'internal_status' => OrderStatus::Delivered,
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => OrderStatus::ServicingRequired->value,
                'to_status' => OrderStatus::Delivered->value,
                'changed_by_id' => $showroomManager->id,
                'changed_by_role' => UserRole::ShowroomManager->value,
                'remarks' => filled($resolutionNotes) ? "Servicing completed: {$resolutionNotes}" : 'Servicing completed; reverted to Delivered.',
            ]);

            $this->activityLogger->log(
                'SERVICING_COMPLETED',
                "Completed servicing for [{$locked->invoice_no}]; status reverted to Delivered.",
                $showroomManager,
                'order',
                $locked->id
            );

            $order->refresh();

            return $locked->fresh(['servicingTickets', 'statusHistory']);
        });
    }

    private function resolveAdvanceMethod(string $advancePaid, string|PaymentMethod|null $method): ?PaymentMethod
    {
        if (bccomp($advancePaid, '0.00', 2) <= 0) {
            return null;
        }

        if ($method instanceof PaymentMethod) {
            return $method;
        }

        if (! $method) {
            throw new InvalidArgumentException('Payment method is required when advance paid is greater than 0.');
        }

        return PaymentMethod::from($method);
    }

    private function syncOrderItemsAndAttachments(Order $order, array $rawItems, array $calcItems, User $actor): void
    {
        $products = ProductCatalog::query()
            ->whereIn('id', collect($rawItems)->pluck('product_id')->all())
            ->get()
            ->keyBy('id');

        foreach ($rawItems as $index => $rawItem) {
            /** @var ProductCatalog|null $product */
            $product = $products->get($rawItem['product_id']);
            if (! $product) {
                throw new InvalidArgumentException('Invalid product selected.');
            }
            if (! $product->is_active && ! $order->internal_status->isApprovedOrLater()) {
                throw new InvalidArgumentException("Product [{$product->model_code}] is archived and cannot be added to new orders.");
            }

            $itemCalc = $calcItems[$index];

            $sizeType = $rawItem['size_type'] ?? null;
            $customSize = $sizeType === 'Custom' ? ($rawItem['custom_size'] ?? null) : null;

            $orderItem = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'model_code_snapshot' => $product->model_code,
                'model_name_snapshot' => $product->model_name,
                'quantity' => $itemCalc['quantity'],
                'unit_price' => $itemCalc['unit_price'],
                'line_total' => $itemCalc['line_total'],
                'wood_type' => $rawItem['wood_type'] ?? $product->default_wood_type,
                'polish_color' => $rawItem['polish_color'] ?? $product->default_polish_color,
                'size_type' => $sizeType,
                'custom_size' => $customSize,
                'custom_notes' => $rawItem['custom_notes'] ?? null,
            ]);

            foreach ($rawItem['product_sample_photos'] ?? [] as $filePath) {
                $this->createAttachment($order, $orderItem->id, AttachmentType::ProductSamplePhoto, $filePath, $actor);
            }

            foreach ($rawItem['color_photos'] ?? [] as $filePath) {
                $this->createAttachment($order, $orderItem->id, AttachmentType::ColorSamplePhoto, $filePath, $actor);
            }

            foreach ($rawItem['reference_files'] ?? [] as $filePath) {
                $this->createAttachment($order, $orderItem->id, AttachmentType::ReferenceDesign, $filePath, $actor);
            }
        }
    }

    private function createAttachment(
        Order $order,
        ?int $orderItemId,
        AttachmentType $type,
        string $fileUrl,
        User $actor,
    ): OrderAttachment {
        $normalized = ltrim(str_replace('\\', '/', trim($fileUrl)), '/');
        if ($normalized === '' || str_contains($normalized, '..') || ! str_starts_with($normalized, 'order-attachments/')) {
            throw new InvalidArgumentException('Invalid attachment storage path.');
        }

        $attachment = OrderAttachment::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $orderItemId,
            'attachment_type' => $type,
            'file_url' => $normalized,
            'uploaded_by_id' => $actor->id,
        ]);

        if (! $type->isInvoice()) {
            if (config('queue.default') === 'sync') {
                ProcessUploadedImageJob::dispatchSync('local', $normalized, 'order_attachments', 'file_url', $attachment->id);
            } else {
                ProcessUploadedImageJob::dispatch('local', $normalized, 'order_attachments', 'file_url', $attachment->id)
                    ->afterCommit();
            }
        }

        return $attachment;
    }

    private function dispatchInvoicePdf(int $orderId, AttachmentType $type, int $actorId): void
    {
        if (config('queue.default') === 'sync') {
            GenerateOrderInvoicePdfJob::dispatchSync($orderId, $type->value, $actorId);

            return;
        }

        GenerateOrderInvoicePdfJob::dispatch($orderId, $type->value, $actorId)->afterCommit();
    }

    /**
     * @param  array<int, string>  $with
     */
    private function lockOrderForUpdate(int $orderId, array $with = []): Order
    {
        $query = Order::query()->whereKey($orderId)->lockForUpdate();
        if ($with !== []) {
            $query->with($with);
        }

        return $query->firstOrFail();
    }

    private function syncEditedFactoryItems(Order $locked, array $rawItems, array $calcItems, User $actor): void
    {
        $products = ProductCatalog::query()
            ->whereIn('id', collect($rawItems)->pluck('product_id')->all())
            ->get()
            ->keyBy('id');

        $existingById = $locked->items->keyBy('id');
        $keptIds = [];

        foreach ($rawItems as $index => $rawItem) {
            /** @var ProductCatalog|null $product */
            $product = $products->get($rawItem['product_id']);
            if (! $product) {
                throw new InvalidArgumentException('Invalid product selected.');
            }

            $itemCalc = $calcItems[$index];
            $sizeType = $rawItem['size_type'] ?? null;
            $customSize = $sizeType === 'Custom' ? ($rawItem['custom_size'] ?? null) : null;
            $existingId = ! empty($rawItem['order_item_id']) ? (int) $rawItem['order_item_id'] : null;

            $attributes = [
                'product_id' => $product->id,
                'model_code_snapshot' => $product->model_code,
                'model_name_snapshot' => $product->model_name,
                'quantity' => $itemCalc['quantity'],
                'unit_price' => $itemCalc['unit_price'],
                'line_total' => $itemCalc['line_total'],
                'wood_type' => $rawItem['wood_type'] ?? $product->default_wood_type,
                'polish_color' => $rawItem['polish_color'] ?? $product->default_polish_color,
                'size_type' => $sizeType,
                'custom_size' => $customSize,
                'custom_notes' => $rawItem['custom_notes'] ?? null,
            ];

            if ($existingId && $existingById->has($existingId)) {
                $existingById->get($existingId)->update($attributes);
                $keptIds[] = $existingId;
            } else {
                $created = OrderItem::query()->create(array_merge($attributes, ['order_id' => $locked->id]));
                $keptIds[] = $created->id;

                foreach ($rawItem['product_sample_photos'] ?? [] as $filePath) {
                    $this->createAttachment($locked, $created->id, AttachmentType::ProductSamplePhoto, $filePath, $actor);
                }

                foreach ($rawItem['color_photos'] ?? [] as $filePath) {
                    $this->createAttachment($locked, $created->id, AttachmentType::ColorSamplePhoto, $filePath, $actor);
                }

                foreach ($rawItem['reference_files'] ?? [] as $filePath) {
                    $this->createAttachment($locked, $created->id, AttachmentType::ReferenceDesign, $filePath, $actor);
                }
            }
        }

        $removedIds = $existingById->keys()->diff($keptIds)->all();
        if ($removedIds !== []) {
            $locked->attachments()
                ->whereIn('order_item_id', $removedIds)
                ->whereIn('attachment_type', [
                    AttachmentType::ReferenceDesign->value,
                    AttachmentType::ProductSamplePhoto->value,
                    AttachmentType::ColorSamplePhoto->value,
                ])
                ->delete();

            OrderItem::query()->whereIn('id', $removedIds)->delete();
        }
    }

    private function sanitizeVoiceNotePath(mixed $raw): ?string
    {
        $path = ltrim(str_replace('\\', '/', trim((string) ($raw ?? ''))), '/');
        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'voice-notes/')) {
            return null;
        }

        return $path;
    }

    /**
     * Super Admin soft delete of any order (any status).
     * Keeps order items, payment transactions, status history, and files completely untouched.
     * Invoice number sequence is separate and never reused.
     */
    public function softDeleteOrderBySuperAdmin(User $actor, Order $order, string $reason, string $typedInvoiceNo): Order
    {
        if (! $actor->isRole(UserRole::SuperAdmin)) {
            throw new AuthorizationException('Only Super Admin can delete orders.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Please enter a reason for deleting this order.');
        }

        $expectedInvoice = trim((string) $order->invoice_no);
        if (strcasecmp(trim($typedInvoiceNo), $expectedInvoice) !== 0) {
            throw new InvalidArgumentException("Please type the exact invoice number ({$expectedInvoice}) to confirm deletion.");
        }

        return DB::transaction(function () use ($actor, $order, $trimmedReason): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'deleted_by' => $actor->id,
                'delete_reason' => $trimmedReason,
            ])->save();

            $locked->delete();

            $this->activityLogger->log(
                'ORDER_SOFT_DELETED',
                "Super Admin deleted order [{$locked->invoice_no}]. Reason: {$trimmedReason}",
                $actor,
                'order',
                $locked->id
            );

            AnalyticsService::flushCache();

            return $locked->fresh();
        });
    }

    /**
     * Super Admin restore of a soft-deleted order.
     */
    public function restoreOrderBySuperAdmin(User $actor, int $orderId): Order
    {
        if (! $actor->isRole(UserRole::SuperAdmin)) {
            throw new AuthorizationException('Only Super Admin can restore deleted orders.');
        }

        return DB::transaction(function () use ($actor, $orderId): Order {
            $locked = Order::onlyTrashed()->whereKey($orderId)->lockForUpdate()->firstOrFail();

            $locked->restore();
            $locked->forceFill([
                'deleted_by' => null,
                'delete_reason' => null,
            ])->save();

            $this->activityLogger->log(
                'ORDER_RESTORED',
                "Super Admin restored deleted order [{$locked->invoice_no}].",
                $actor,
                'order',
                $locked->id
            );

            AnalyticsService::flushCache();

            return $locked->fresh();
        });
    }

    /**
     * Update ONLY the delivery charge (or Free / Not decided) on an approved order before delivery.
     * Allowed roles: Super Admin and Showroom Manager only.
     * Never changes invoice_no, internal_status, or production step; regenerates a fresh invoice PDF.
     */
    public function updateApprovedDeliveryCharge(
        User $actor,
        Order $order,
        int|float|string|null $deliveryCharge = null,
        bool $isFreeDelivery = false,
        ?string $reason = null,
    ): Order {
        if (! in_array($actor->role, [UserRole::SuperAdmin, UserRole::ShowroomManager], true)) {
            throw new AuthorizationException('Only Super Admin and Showroom Manager can update the delivery charge after approval.');
        }

        return DB::transaction(function () use ($actor, $order, $deliveryCharge, $isFreeDelivery, $reason): Order {
            $locked = Order::withTrashed()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->trashed()) {
                throw new InvalidArgumentException('Cannot update delivery charge on a deleted order.');
            }

            if ($locked->internal_status === OrderStatus::Cancelled) {
                throw new InvalidArgumentException('Cannot update delivery charge on a cancelled order.');
            }

            if ($locked->internal_status === OrderStatus::Delivered || $locked->delivered_at !== null) {
                throw new InvalidArgumentException('Cannot update delivery charge after the order has been delivered.');
            }

            if ($locked->internal_status === OrderStatus::ServicingRequired) {
                throw new InvalidArgumentException('Cannot update delivery charge on a servicing order.');
            }

            if (! $locked->internal_status->isApprovedOrLater()) {
                throw new InvalidArgumentException('Delivery charge can only be updated here after the order is approved.');
            }

            $oldLabel = $locked->deliveryChargeLabel(false);

            if ($isFreeDelivery) {
                $newDelivery = '0.00';
                $newIsFree = true;
            } else {
                $raw = is_string($deliveryCharge) ? trim($deliveryCharge) : $deliveryCharge;
                if ($raw === null || $raw === '') {
                    $newDelivery = '0.00';
                    $newIsFree = false;
                } else {
                    $amountDec = $this->calculator->toMoney($raw, 'Delivery charge');
                    if (bccomp($amountDec, '0.00', 2) <= 0) {
                        $newDelivery = '0.00';
                        $newIsFree = false;
                    } else {
                        $newDelivery = $amountDec;
                        $newIsFree = false;
                    }
                }
            }

            $subTotal = $this->calculator->toMoney((string) $locked->sub_total, 'Sub-total');
            $discount = $this->calculator->toMoney((string) $locked->discount, 'Discount');
            $mattress = $this->calculator->toMoney((string) ($locked->mattress_price ?? '0.00'), 'Mattress price');
            $totalPaid = $this->calculator->toMoney((string) $locked->total_paid, 'Total paid');

            $newGrandTotal = bcadd(bcadd(bcsub($subTotal, $discount, 2), $mattress, 2), $newDelivery, 2);

            if (bccomp($newGrandTotal, $totalPaid, 2) < 0) {
                throw new InvalidArgumentException(
                    "Cannot set delivery charge: new total (৳{$newGrandTotal}) would be lower than the amount already paid (৳{$totalPaid})."
                );
            }

            $newDue = bcsub($newGrandTotal, $totalPaid, 2);
            $newPaymentStatus = $this->calculator->derivePaymentStatus($newGrandTotal, $totalPaid, false);
            $newAllPaidAt = bccomp($newDue, '0.00', 2) <= 0
                ? ($locked->all_paid_invoice_generated_at ?? now())
                : null;

            $locked->update([
                'delivery_charge' => $newDelivery,
                'is_free_delivery' => $newIsFree,
                'grand_total' => $newGrandTotal,
                'due_amount' => $newDue,
                'payment_status' => $newPaymentStatus,
                'all_paid_invoice_generated_at' => $newAllPaidAt,
            ]);

            $newLabel = $locked->deliveryChargeLabel(false);
            $cleanReason = trim((string) ($reason ?? ''));
            $historyNote = "Delivery charge updated: {$oldLabel} -> {$newLabel}"
                .($cleanReason !== '' ? " ({$cleanReason})" : '');

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => $locked->internal_status->value,
                'to_status' => $locked->internal_status->value,
                'changed_by_id' => $actor->id,
                'changed_by_role' => $actor->role->value,
                'remarks' => $historyNote,
            ]);

            $this->activityLogger->log(
                'DELIVERY_CHARGE_UPDATED',
                "Updated delivery charge on [{$locked->invoice_no}]: {$oldLabel} -> {$newLabel}."
                    .($cleanReason !== '' ? " Reason: {$cleanReason}" : ''),
                $actor,
                'order',
                $locked->id,
            );

            $salesperson = $locked->salesManager;
            if ($salesperson && $salesperson->id !== $actor->id && $salesperson->status === UserStatus::Active) {
                $this->notificationService->notifyUser(
                    $salesperson,
                    'Delivery charge updated',
                    "Order {$locked->invoice_no} delivery charge changed ({$oldLabel} -> {$newLabel}) by {$actor->name}.",
                    'order',
                    $locked->id,
                    false,
                );
            }

            $pdfType = bccomp($newDue, '0.00', 2) <= 0
                ? AttachmentType::AllPaidInvoicePdf
                : AttachmentType::RevisedInvoicePdf;
            $this->dispatchInvoicePdf($locked->id, $pdfType, $actor->id);

            AnalyticsService::flushCache();

            return $locked->fresh(['items', 'attachments', 'statusHistory', 'paymentTransactions', 'whatsappLogs']);
        });
    }
}
