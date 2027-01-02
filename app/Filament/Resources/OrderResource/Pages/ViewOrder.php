<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderInternalNote;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Services\ActivityLogger;
use App\Services\CatalogCacheService;
use App\Services\ImageOptimizationService;
use App\Services\NotificationService;
use App\Services\OrderInternalNoteService;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use App\Support\InvoiceDeliveryStatus;
use App\Support\WhatsappLink;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected static string $view = 'filament.resources.order-resource.pages.view-order';

    public ?string $activeDetailTab = null;

    public string $newInternalNoteText = '';

    public ?string $newInternalNoteVoicePath = null;

    public ?string $newInternalNoteVoiceMime = null;

    public ?int $newInternalNoteVoiceDuration = null;

    public ?string $newInternalNoteError = null;

    public string $newNoteRecipientScope = 'everyone';

    /** @var array<int, int|string> */
    public array $newNoteRecipientIds = [];

    public ?int $replyToNoteId = null;

    public ?string $replyToNotePreview = null;

    public ?string $replyToNoteAuthor = null;

    public bool $deliveryChargeModalOpen = false;

    public string $deliveryChargeAmountInput = '';

    public bool $deliveryChargeFreeInput = false;

    public string $deliveryChargeReasonInput = '';

    public ?string $deliveryChargeModalError = null;

    /**
     * @return ?array{state: string, label: string, short_date: ?string, sent_at_dhaka: ?string, sent_by: ?string, tone: string}
     */
    public function getInvoiceDeliveryStatus(): ?array
    {
        $user = auth()->user();
        /** @var Order|null $order */
        $order = $this->record;
        if (! $user || ! $order || $user->isRole(UserRole::FactoryManager)) {
            return null;
        }

        return InvoiceDeliveryStatus::forOrder($order);
    }

    public function canMarkInvoiceSentStatus(): bool
    {
        $user = auth()->user();
        /** @var Order|null $order */
        $order = $this->record;

        return $user !== null
            && $order !== null
            && WhatsappMessageService::canUse($user)
            && InvoiceDeliveryStatus::isEligible($order);
    }

    public function markInvoiceAsSent(): void
    {
        if (! $this->canMarkInvoiceSentStatus()) {
            abort(403);
        }

        /** @var Order $order */
        $order = $this->record;
        app(WhatsappMessageService::class)->markInvoiceAsSent(auth()->user(), $order);
        $this->record = $order->fresh(['whatsappLogs', 'statusHistory', 'items', 'attachments', 'paymentTransactions']);

        Notification::make()
            ->title('Invoice marked as sent')
            ->success()
            ->send();
    }

    public function markInvoiceAsNotSent(): void
    {
        if (! $this->canMarkInvoiceSentStatus()) {
            abort(403);
        }

        /** @var Order $order */
        $order = $this->record;
        app(WhatsappMessageService::class)->markInvoiceAsNotSent(auth()->user(), $order);
        $this->record = $order->fresh(['whatsappLogs', 'statusHistory', 'items', 'attachments', 'paymentTransactions']);

        Notification::make()
            ->title('Invoice marked as not sent')
            ->success()
            ->send();
    }

    public function canEditDeliveryChargeAfterApproval(): bool
    {
        $user = auth()->user();
        /** @var Order|null $order */
        $order = $this->record;

        if (! $user || ! $order) {
            return false;
        }

        if (! in_array($user->role, [UserRole::SuperAdmin, UserRole::ShowroomManager], true)) {
            return false;
        }

        if ($order->trashed() || $order->delivered_at !== null) {
            return false;
        }

        return in_array($order->internal_status, [
            OrderStatus::OrderApproved,
            OrderStatus::InProduction,
            OrderStatus::ProductionDone,
            OrderStatus::PolishRunning,
            OrderStatus::ReadyToDelivery,
        ], true);
    }

    public function deliveryChargeChangedAfterWhatsapp(): bool
    {
        /** @var Order|null $order */
        $order = $this->record;
        if (! $order) {
            return false;
        }

        $latestWaAt = $order->whatsappLogs
            ->whereIn('message_type', ['order_confirmed', 'invoice', 'revised_invoice', 'pdf_share', 'pdf_download'])
            ->max('opened_at') ?? $order->whatsapp_sent_at;

        if (! $latestWaAt) {
            return false;
        }

        $latestDeliveryChangeAt = $order->statusHistory
            ->filter(fn ($h): bool => str_starts_with((string) ($h->remarks ?? ''), 'Delivery charge updated:'))
            ->max('created_at');

        if (! $latestDeliveryChangeAt) {
            return false;
        }

        return Carbon::parse($latestDeliveryChangeAt)->greaterThanOrEqualTo(Carbon::parse($latestWaAt));
    }

    public function openDeliveryChargeModal(): void
    {
        if (! $this->canEditDeliveryChargeAfterApproval()) {
            abort(403);
        }

        /** @var Order $order */
        $order = $this->record;
        $this->deliveryChargeFreeInput = (bool) $order->is_free_delivery;
        $this->deliveryChargeAmountInput = (! $this->deliveryChargeFreeInput && (float) ($order->delivery_charge ?? 0) > 0)
            ? rtrim(rtrim(number_format((float) $order->delivery_charge, 2, '.', ''), '0'), '.')
            : '';
        $this->deliveryChargeReasonInput = '';
        $this->deliveryChargeModalError = null;
        $this->deliveryChargeModalOpen = true;
    }

    public function closeDeliveryChargeModal(): void
    {
        $this->deliveryChargeModalOpen = false;
        $this->deliveryChargeModalError = null;
    }

    public function saveDeliveryCharge(): void
    {
        if (! $this->canEditDeliveryChargeAfterApproval()) {
            abort(403);
        }

        try {
            /** @var Order $order */
            $order = $this->record;
            $updated = app(OrderWorkflowService::class)->updateApprovedDeliveryCharge(
                auth()->user(),
                $order,
                $this->deliveryChargeFreeInput ? '0' : $this->deliveryChargeAmountInput,
                $this->deliveryChargeFreeInput,
                $this->deliveryChargeReasonInput,
            );

            $this->record = $updated;
            $this->deliveryChargeModalOpen = false;
            $this->deliveryChargeModalError = null;

            Notification::make()
                ->title('Delivery charge updated')
                ->body('Order total, due, and invoice PDF have been updated.')
                ->success()
                ->send();
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (InvalidArgumentException $e) {
            $this->deliveryChargeModalError = $e->getMessage();
        }
    }

    public function getTitle(): string
    {
        return (string) ($this->record?->invoice_no ?: 'Order');
    }

    public function openDetailTab(string $tab): void
    {
        $this->activeDetailTab = $this->activeDetailTab === $tab ? null : $tab;
    }

    public function attachNewNoteVoice(string $path, string $mime, int $duration): void
    {
        $cleanPath = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($cleanPath === '' || str_contains($cleanPath, '..') || ! str_starts_with($cleanPath, 'voice-notes/')) {
            $this->newInternalNoteError = 'Invalid voice note path.';

            return;
        }
        if (! Storage::disk('local')->exists($cleanPath)) {
            $this->newInternalNoteError = 'Voice file not found. Please try again.';

            return;
        }

        if ($this->newInternalNoteVoicePath && $this->newInternalNoteVoicePath !== $cleanPath && Storage::disk('local')->exists($this->newInternalNoteVoicePath)) {
            Storage::disk('local')->delete($this->newInternalNoteVoicePath);
        }

        $this->newInternalNoteError = null;
        $this->newInternalNoteVoicePath = $cleanPath;
        $this->newInternalNoteVoiceMime = $mime ?: 'audio/webm';
        $this->newInternalNoteVoiceDuration = max(1, min(120, $duration));
    }

    public function clearNewNoteVoice(): void
    {
        if ($this->newInternalNoteVoicePath && Storage::disk('local')->exists($this->newInternalNoteVoicePath)) {
            Storage::disk('local')->delete($this->newInternalNoteVoicePath);
        }
        $this->newInternalNoteVoicePath = null;
        $this->newInternalNoteVoiceMime = null;
        $this->newInternalNoteVoiceDuration = null;
        $this->newInternalNoteError = null;
    }

    /**
     * Active staff who can view this order (excluding current user for recipient selection).
     *
     * @return array<int, array{id: int, name: string, role: string, role_value: string}>
     */
    public function getEligibleNoteRecipients(): array
    {
        /** @var Order $order */
        $order = $this->record;
        $meId = auth()->id();

        return app(OrderInternalNoteService::class)
            ->eligibleStaffForOrder($order)
            ->filter(fn ($u): bool => $u->id !== $meId)
            ->map(fn ($u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->role->label(),
                'role_value' => $u->role->value,
            ])
            ->values()
            ->all();
    }

    public function selectQuickRecipients(string $group): void
    {
        /** @var Order $order */
        $order = $this->record;
        $eligible = collect($this->getEligibleNoteRecipients());

        $ids = match ($group) {
            'salesperson' => $order->sales_manager_id
                ? $eligible->where('id', (int) $order->sales_manager_id)->pluck('id')->all()
                : [],
            'factory' => $eligible->where('role_value', UserRole::FactoryManager->value)->pluck('id')->all(),
            'showroom' => $eligible->where('role_value', UserRole::ShowroomManager->value)->pluck('id')->all(),
            default => [],
        };

        $this->newNoteRecipientScope = 'selected';
        $this->newNoteRecipientIds = array_values(array_unique(array_merge(
            array_map('intval', $this->newNoteRecipientIds),
            array_map('intval', $ids)
        )));
    }

    public function startReplyToNote(int $noteId): void
    {
        /** @var Order $order */
        $order = $this->record;
        $user = auth()->user();
        if (! $user) {
            return;
        }

        $parent = OrderInternalNote::query()
            ->with(['author', 'recipients'])
            ->where('order_id', $order->id)
            ->whereNull('hidden_at')
            ->whereKey($noteId)
            ->first();

        if (! $parent) {
            return;
        }

        $this->replyToNoteId = $parent->id;
        $this->replyToNoteAuthor = $parent->author?->name ?: 'Staff';
        $this->replyToNotePreview = filled($parent->body)
            ? mb_strimwidth(trim((string) $parent->body), 0, 100, '...')
            : '[Voice note]';

        $defaultIds = app(OrderInternalNoteService::class)->defaultReplyRecipients($parent, $user);
        if ($defaultIds !== []) {
            $this->newNoteRecipientScope = 'selected';
            $this->newNoteRecipientIds = $defaultIds;
        } else {
            $this->newNoteRecipientScope = 'everyone';
            $this->newNoteRecipientIds = [];
        }
    }

    public function cancelReplyToNote(): void
    {
        $this->replyToNoteId = null;
        $this->replyToNoteAuthor = null;
        $this->replyToNotePreview = null;
    }

    public function addInternalNote(): void
    {
        /** @var Order $order */
        $order = $this->record;
        $user = auth()->user();
        abort_unless($user !== null, 403);
        Gate::authorize('view', $order);

        try {
            $hadVoice = filled($this->newInternalNoteVoicePath);
            app(OrderInternalNoteService::class)->createMessage(
                $order,
                $user,
                $this->newInternalNoteText,
                $this->newInternalNoteVoicePath,
                $this->newInternalNoteVoiceMime,
                $this->newInternalNoteVoiceDuration,
                $this->newNoteRecipientScope,
                $this->newNoteRecipientIds,
                $this->replyToNoteId,
            );

            $this->newInternalNoteText = '';
            $this->newInternalNoteVoicePath = null;
            $this->newInternalNoteVoiceMime = null;
            $this->newInternalNoteVoiceDuration = null;
            $this->newInternalNoteError = null;
            $this->newNoteRecipientScope = 'everyone';
            $this->newNoteRecipientIds = [];
            $this->cancelReplyToNote();

            $order->unsetRelation('visibleInternalNotes');
            $order->load([
                'visibleInternalNotes.author',
                'visibleInternalNotes.parent.author',
                'visibleInternalNotes.recipients.user',
                'visibleInternalNotes.reactions.user',
            ]);

            Notification::make()
                ->title($hadVoice ? '✓ Voice saved' : 'Internal message sent.')
                ->success()
                ->send();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            $this->newInternalNoteError = $e->getMessage();
        }
    }

    public function hideInternalNote(int $noteId): void
    {
        $user = auth()->user();
        abort_unless($user?->isRole(UserRole::SuperAdmin) === true, 403);

        /** @var Order $order */
        $order = $this->record;
        $note = OrderInternalNote::query()
            ->where('order_id', $order->id)
            ->whereKey($noteId)
            ->firstOrFail();

        $note->forceFill([
            'hidden_at' => now(),
            'hidden_by_id' => $user->id,
        ])->save();

        app(ActivityLogger::class)->log(
            'INTERNAL_NOTE_HIDDEN',
            "Hid internal note #{$note->id} on order [{$order->invoice_no}].",
            $user,
            'order',
            $order->id
        );

        $order->unsetRelation('visibleInternalNotes');
        $order->load([
            'visibleInternalNotes.author',
            'visibleInternalNotes.parent.author',
            'visibleInternalNotes.recipients.user',
            'visibleInternalNotes.reactions.user',
        ]);

        Notification::make()->title('Internal note hidden.')->success()->send();
    }

    public function toggleInternalNoteReaction(int $noteId, string $reaction): void
    {
        $user = auth()->user();
        abort_unless($user !== null, 403);

        /** @var Order $order */
        $order = $this->record;
        Gate::forUser($user)->authorize('view', $order);

        $note = OrderInternalNote::query()
            ->where('order_id', $order->id)
            ->whereNull('hidden_at')
            ->whereKey($noteId)
            ->firstOrFail();

        app(OrderInternalNoteService::class)->toggleReaction($order, $note, $user, $reaction);

        $order->unsetRelation('visibleInternalNotes');
        $order->load([
            'visibleInternalNotes.author',
            'visibleInternalNotes.parent.author',
            'visibleInternalNotes.recipients.user',
            'visibleInternalNotes.reactions.user',
        ]);
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->eagerLoadOrderRelations();

        if (auth()->user() && $this->record instanceof Order) {
            app(NotificationService::class)->markEntitiesReadForUser(
                auth()->user(),
                ['order', 'change_request', 'servicing', 'delivery_reminder', 'internal_note'],
                $this->record->id
            );

            app(OrderInternalNoteService::class)->markOrderNotesSeenForUser($this->record, auth()->user());

            $replyId = request()->integer('replyNote');
            if ($replyId > 0) {
                $this->startReplyToNote($replyId);
            }
        }
    }

    public function hydrate(): void
    {
        $this->eagerLoadOrderRelations();
    }

    public function rendering(): void
    {
        $this->eagerLoadOrderRelations();
    }

    private function eagerLoadOrderRelations(): void
    {
        if (! $this->record instanceof Order) {
            return;
        }

        $relations = [
            'customer',
            'salesManager',
            'items.attachments',
            'items.product',
            'attachments',
            'visibleInternalNotes.author',
            'visibleInternalNotes.parent.author',
            'visibleInternalNotes.recipients.user',
            'visibleInternalNotes.reactions.user',
        ];

        $isFactory = auth()->user()?->isRole(UserRole::FactoryManager) === true;

        if ($this->record->showroom_manager_id !== null) {
            $relations[] = 'showroomManager';
        }
        if ($this->record->factory_qc_verified_by_id !== null) {
            $relations[] = 'factoryQcVerifiedBy';
        }
        if ($this->record->showroom_qc_verified_by_id !== null) {
            $relations[] = 'showroomQcVerifiedBy';
        }
        if ($this->record->customer_confirmation_sent_by_id !== null) {
            $relations[] = 'customerConfirmationSentBy';
        }
        if (! $isFactory) {
            $relations[] = 'whatsappLogs.user';
            if (in_array($this->record->internal_status, [OrderStatus::Delivered, OrderStatus::ServicingRequired], true)) {
                $relations[] = 'servicingTickets';
            }
        }

        $this->record->loadMissing($relations);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('short_summary')
                ->label('Short Summary')
                ->color('gray')
                ->icon('heroicon-o-document-text')
                ->modalHeading('Order Short Summary')
                ->modalContent(fn (Order $record) => view('filament.infolists.order-short-summary', ['record' => $record]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),

            Actions\EditAction::make()
                ->visible(fn (Order $record): bool => Gate::allows('update', $record)),

            Actions\DeleteAction::make()
                ->visible(fn (Order $record): bool => auth()->user()?->isRole(UserRole::SalesManager) === true && Gate::allows('delete', $record))
                ->using(fn (Order $record): bool => app(OrderWorkflowService::class)->deleteOrderBeforeApproval(auth()->user(), $record))
                ->successRedirectUrl(OrderResource::getUrl('index')),

            Actions\Action::make('super_admin_delete')
                ->label('Delete Order')
                ->color('danger')
                ->icon('heroicon-o-trash')
                ->modalHeading(fn (Order $record): string => "Delete {$record->invoice_no}?")
                ->modalDescription('This soft-deletes the order and removes it from lists, totals, and reports. Order items, payments, history, and files are preserved. You can restore it later from the Deleted filter.')
                ->modalSubmitActionLabel('Delete Order')
                ->visible(fn (Order $record): bool => Gate::allows('softDeleteOrder', $record))
                ->form(fn (Order $record): array => [
                    Forms\Components\Textarea::make('reason')
                        ->label('Reason for deleting')
                        ->placeholder('e.g. Duplicate test entry, entered by mistake')
                        ->required()
                        ->rows(2)
                        ->maxLength(500),
                    Forms\Components\TextInput::make('confirm_invoice')
                        ->label("Type {$record->invoice_no} to confirm")
                        ->placeholder($record->invoice_no)
                        ->required(),
                ])
                ->action(function (Order $record, array $data): void {
                    try {
                        app(OrderWorkflowService::class)->softDeleteOrderBySuperAdmin(
                            auth()->user(),
                            $record,
                            (string) ($data['reason'] ?? ''),
                            (string) ($data['confirm_invoice'] ?? ''),
                        );

                        Notification::make()
                            ->title("Order {$record->invoice_no} deleted.")
                            ->success()
                            ->send();

                        $this->redirect(OrderResource::getUrl('index'));
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()->title('Cannot Delete Order')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('verify_payment')
                ->label('Verify Payment')
                ->color('info')
                ->icon('heroicon-o-check-badge')
                ->requiresConfirmation()
                ->modalDescription(fn (Order $record): string => 'Confirm you have verified the advance payment of BDT '.number_format((float) $record->advance_paid, 2)." for {$record->invoice_no}.")
                ->visible(fn (Order $record): bool => Gate::allows('verifyPayment', $record) && ! $record->is_payment_verified)
                ->action(function (Order $record): void {
                    try {
                        app(OrderWorkflowService::class)->verifyPayment(auth()->user(), $record);

                        Notification::make()
                            ->title('Payment marked as verified.')
                            ->success()
                            ->send();

                        $this->refreshFormData(['is_payment_verified', 'showroom_manager_id']);
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()->title('Cannot Verify Payment')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('approve_order')
                ->label('Approve Order')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->requiresConfirmation()
                ->modalDescription(fn (Order $record): string => "Approving {$record->invoice_no} will lock edits, generate the Invoice PDF with QR code, and route to {$record->fulfillment_source->label()}.")
                ->form(fn (Order $record): array => [
                    Forms\Components\Radio::make('approval_date_mode')
                        ->label('Approval / Invoice Date')
                        ->options([
                            'current' => 'Approve with current date (Today, '.ErpDate::nowDhaka()->format('d M Y').')',
                            'actual_order_date' => 'Approve with actual order date ('.($record->order_date?->format('d M Y') ?? ErpDate::formatDhaka($record->created_at, 'd M Y')).')',
                        ])
                        ->default('current')
                        ->live()
                        ->required(),
                    Forms\Components\DatePicker::make('custom_approval_date')
                        ->label('Actual Approval / Issue Date')
                        ->default(fn (): string => $record->order_date?->toDateString() ?? ErpDate::toDhaka($record->created_at)->toDateString())
                        ->maxDate(fn () => ErpDate::nowDhaka()->toDateString())
                        ->native(false)
                        ->closeOnDateSelection()
                        ->visible(fn (Forms\Get $get): bool => $get('approval_date_mode') === 'actual_order_date')
                        ->required(fn (Forms\Get $get): bool => $get('approval_date_mode') === 'actual_order_date'),
                ])
                ->visible(fn (Order $record): bool => Gate::allows('approve', $record))
                ->action(function (Order $record, array $data): void {
                    try {
                        $approved = app(OrderWorkflowService::class)->approveOrder(
                            auth()->user(),
                            $record,
                            (string) ($data['approval_date_mode'] ?? 'current'),
                            $data['custom_approval_date'] ?? null,
                        );

                        Notification::make()
                            ->title("Order approved ({$approved->internal_status->label()}). Invoice PDF generated.")
                            ->success()
                            ->send();

                        $this->refreshFormData(['internal_status', 'approved_at', 'showroom_manager_id']);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()
                            ->title('Cannot Approve Order')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Actions\Action::make('request_correction')
                ->label('Request Correction')
                ->color('danger')
                ->icon('heroicon-o-arrow-uturn-left')
                ->visible(fn (Order $record): bool => Gate::allows('requestCorrection', $record))
                ->form([
                    Forms\Components\Textarea::make('message')
                        ->label('Correction Query / Reason')
                        ->required()
                        ->rows(3),
                ])
                ->action(function (Order $record, array $data): void {
                    try {
                        app(OrderWorkflowService::class)->requestCorrection(auth()->user(), $record, $data['message']);

                        Notification::make()
                            ->title('Correction requested. Order returned to Sales Manager.')
                            ->warning()
                            ->send();

                        $this->refreshFormData(['internal_status', 'is_payment_verified']);
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()->title('Action Failed')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('resubmit_order')
                ->label('Resubmit for Approval')
                ->color('primary')
                ->icon('heroicon-o-paper-airplane')
                ->visible(fn (Order $record): bool => Gate::allows('resubmit', $record))
                ->form([
                    Forms\Components\Textarea::make('message')
                        ->label('Reply / Fix Note for Showroom')
                        ->required()
                        ->rows(3),
                ])
                ->action(function (Order $record, array $data): void {
                    try {
                        app(OrderWorkflowService::class)->resubmitOrder(auth()->user(), $record, $data['message']);

                        Notification::make()
                            ->title('Order resubmitted to Showroom Manager.')
                            ->success()
                            ->send();

                        $this->refreshFormData(['internal_status', 'is_payment_verified']);
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()->title('Action Failed')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('mark_factory_understood')
                ->label('Order Understood (বুঝে নিলাম)')
                ->color('info')
                ->icon('heroicon-o-hand-thumb-up')
                ->requiresConfirmation()
                ->modalHeading('Confirm Order Understanding')
                ->modalDescription('Are all specifications, measurements, wood & color clear? Marking this shows you have understood the job (production will not start yet until you click Start Production).')
                ->visible(fn (Order $record): bool => Gate::allows('markUnderstood', $record))
                ->action(function (Order $record): void {
                    app(OrderWorkflowService::class)->markFactoryUnderstood(auth()->user(), $record);
                    $record->refresh();

                    Notification::make()
                        ->title('Order marked as Understood (Production not started yet).')
                        ->success()
                        ->send();

                    $this->refreshFormData(['factory_understood_at', 'factory_understood_by_id']);
                }),

            Actions\Action::make('confirm_production')
                ->label('Start Production')
                ->color('primary')
                ->icon('heroicon-o-wrench-screwdriver')
                ->requiresConfirmation()
                ->modalHeading('Start Production')
                ->modalDescription('Move this order to In Production?')
                ->visible(fn (Order $record): bool => Gate::allows('confirmProduction', $record))
                ->action(function (Order $record): void {
                    app(OrderWorkflowService::class)->confirmProduction(
                        auth()->user(),
                        $record
                    );
                    $record->refresh();

                    Notification::make()
                        ->title('Production started.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['internal_status', 'production_started_at']);
                }),

            Actions\Action::make('mark_production_done')
                ->label('Mark Production Done')
                ->color('success')
                ->icon('heroicon-o-shield-check')
                ->visible(fn (Order $record): bool => Gate::allows('markProductionDone', $record))
                ->modalHeading('Factory Quality Check')
                ->modalDescription('Attach a product photo or enter a note (at least one is required) to verify quality and mark Production Done.')
                ->modalSubmitActionLabel('Verify Quality & Mark Done')
                ->form([
                    Forms\Components\FileUpload::make('factory_qc_photo')
                        ->label('Product photo')
                        ->placeholder('📷 Add product photo (camera or gallery)')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                        ->disk('local')
                        ->directory('order-attachments')
                        ->visibility('private')
                        ->maxSize(15360)
                        ->imageResizeTargetWidth('1280'),
                    Forms\Components\Textarea::make('factory_qc_note')
                        ->label('Note')
                        ->placeholder('e.g. Photo already sent')
                        ->rows(2)
                        ->maxLength(1000),
                    Forms\Components\Checkbox::make('factory_qc_verified')
                        ->label('Quality Check Verified — Dimensions, wood & build approved')
                        ->accepted()
                        ->required(),
                ])
                ->action(function (Order $record, array $data): void {
                    $photo = is_string($data['factory_qc_photo'] ?? null) ? trim($data['factory_qc_photo']) : null;
                    $note = is_string($data['factory_qc_note'] ?? null) ? trim($data['factory_qc_note']) : null;

                    try {
                        app(OrderWorkflowService::class)->markProductionDone(
                            auth()->user(),
                            $record,
                            [],
                            (bool) ($data['factory_qc_verified'] ?? false),
                            $photo !== '' ? $photo : null,
                            $note !== '' ? $note : null,
                            requireQcEvidence: true
                        );

                        Notification::make()
                            ->title('Quality Verified & Production marked Done.')
                            ->success()
                            ->send();

                        $this->refreshFormData([
                            'internal_status',
                            'production_done_at',
                            'factory_qc_verified_at',
                            'factory_qc_photo_path',
                            'factory_qc_note',
                        ]);
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()
                            ->title('Cannot Verify QC')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                        $this->halt();
                    }
                }),

            Actions\Action::make('verify_factory_qc')
                ->label('QC Verify')
                ->color('success')
                ->icon('heroicon-o-shield-check')
                ->visible(fn (Order $record): bool => Gate::allows('verifyFactoryQc', $record))
                ->modalHeading('Factory QC Verify')
                ->modalDescription('Attach a product photo or enter a note (at least one is required). Both are allowed.')
                ->modalSubmitActionLabel('Verify QC')
                ->form([
                    Forms\Components\FileUpload::make('factory_qc_photo')
                        ->label('Product photo')
                        ->placeholder('📷 Add product photo (camera or gallery)')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                        ->disk('local')
                        ->directory('order-attachments')
                        ->visibility('private')
                        ->maxSize(15360)
                        ->imageResizeTargetWidth('1280'),
                    Forms\Components\Textarea::make('factory_qc_note')
                        ->label('Note')
                        ->placeholder('e.g. Photo already sent')
                        ->rows(2)
                        ->maxLength(1000),
                ])
                ->action(function (Order $record, array $data): void {
                    $photo = is_string($data['factory_qc_photo'] ?? null) ? trim($data['factory_qc_photo']) : null;
                    $note = is_string($data['factory_qc_note'] ?? null) ? trim($data['factory_qc_note']) : null;

                    try {
                        app(OrderWorkflowService::class)->verifyFactoryQc(
                            auth()->user(),
                            $record,
                            $photo !== '' ? $photo : null,
                            $note !== '' ? $note : null,
                        );

                        Notification::make()
                            ->title('Factory QC verified.')
                            ->success()
                            ->send();

                        $this->refreshFormData([
                            'factory_qc_verified_at',
                            'factory_qc_photo_path',
                            'factory_qc_note',
                        ]);
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()
                            ->title('Cannot Verify QC')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                        $this->halt();
                    }
                }),

            Actions\Action::make('acknowledge_factory_alert')
                ->label('Acknowledge Update / Stop-Work')
                ->color('warning')
                ->icon('heroicon-o-bell-alert')
                ->requiresConfirmation()
                ->visible(function (Order $record): bool {
                    if (! Gate::allows('acknowledgeFactoryAlert', $record)) {
                        return false;
                    }

                    $hasUnackedChanges = $record->changeRequests()->whereNull('factory_acknowledged_at')->exists();
                    $hasUnackedStopWork = $record->internal_status === OrderStatus::Cancelled
                        && $record->stop_work_acknowledged_at === null;

                    return $hasUnackedChanges || $hasUnackedStopWork;
                })
                ->action(function (Order $record): void {
                    app(OrderWorkflowService::class)->acknowledgeFactoryAlert(auth()->user(), $record);

                    Notification::make()
                        ->title('Alert acknowledged.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['stop_work_acknowledged_at']);
                }),

            Actions\Action::make('start_polish')
                ->label('Start Polish / Burnish')
                ->color('primary')
                ->icon('heroicon-o-sparkles')
                ->requiresConfirmation()
                ->visible(fn (Order $record): bool => Gate::allows('startPolish', $record))
                ->action(function (Order $record): void {
                    app(OrderWorkflowService::class)->startPolish(auth()->user(), $record);

                    Notification::make()
                        ->title('Order moved to Polish / Burnish Running.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['internal_status']);
                }),

            Actions\Action::make('showroom_quality_check')
                ->label('Quality Check')
                ->color('success')
                ->icon('heroicon-o-shield-check')
                ->visible(fn (Order $record): bool => Gate::allows('verifyShowroomQc', $record))
                ->modalHeading('Showroom Quality Check')
                ->modalDescription('Inspect the polished furniture before marking it Ready to Deliver.')
                ->modalSubmitActionLabel('Verify Quality')
                ->form([
                    Forms\Components\Checkbox::make('showroom_qc_verified')
                        ->label('Quality Check Verified — Polish, color & finishing inspected')
                        ->accepted()
                        ->required(),
                ])
                ->action(function (Order $record, array $data): void {
                    app(OrderWorkflowService::class)->verifyShowroomQualityCheck(
                        auth()->user(),
                        $record,
                        (bool) ($data['showroom_qc_verified'] ?? false)
                    );

                    Notification::make()
                        ->title('Showroom Quality Check verified.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['showroom_qc_verified_at']);
                }),

            Actions\Action::make('send_customer_confirmation')
                ->label('Send Confirmation to Customer')
                ->color('warning')
                ->icon('heroicon-o-camera')
                ->visible(fn (Order $record): bool => Gate::allows('sendCustomerConfirmation', $record))
                ->modalHeading('Send Polished Photos to Customer (WhatsApp)')
                ->modalDescription('Capture a photo using your Camera or pick photos from Gallery to share via WhatsApp for design & finish confirmation.')
                ->modalSubmitActionLabel('Upload & Open WhatsApp')
                ->form([
                    Forms\Components\FileUpload::make('camera_photos')
                        ->label('Take Photo (Camera)')
                        ->helperText('Opens your device camera directly')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                        ->multiple()
                        ->extraInputAttributes(['accept' => 'image/*', 'capture' => 'environment'])
                        ->disk('local')
                        ->directory('order-attachments')
                        ->visibility('private')
                        ->maxSize(15360)
                        ->imageResizeTargetWidth('1600')
                        ->requiredWithout('gallery_photos'),
                    Forms\Components\FileUpload::make('gallery_photos')
                        ->label('Choose Photos (Gallery)')
                        ->helperText('Pick existing polished product photos from gallery')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                        ->multiple()
                        ->disk('local')
                        ->directory('order-attachments')
                        ->visibility('private')
                        ->maxSize(15360)
                        ->imageResizeTargetWidth('1600')
                        ->requiredWithout('camera_photos'),
                    Forms\Components\Textarea::make('confirmation_note')
                        ->label('Custom Message Note (Optional)')
                        ->rows(2)
                        ->maxLength(500),
                    Forms\Components\Radio::make('phone_choice')
                        ->label('Choose Customer WhatsApp Number')
                        ->options(fn (Order $record): array => app(WhatsappMessageService::class)->phoneOptions($record))
                        ->default('primary')
                        ->visible(fn (Order $record): bool => app(WhatsappMessageService::class)->hasAlternatePhone($record)),
                ])
                ->action(function (Order $record, array $data): void {
                    $photos = array_values(array_merge(
                        $data['camera_photos'] ?? [],
                        $data['gallery_photos'] ?? []
                    ));

                    $service = app(OrderWorkflowService::class);
                    $service->sendCustomerConfirmation(
                        auth()->user(),
                        $record,
                        $photos,
                        $data['confirmation_note'] ?? null
                    );

                    $wa = app(WhatsappMessageService::class);
                    $phoneChoice = (string) ($data['phone_choice'] ?? 'primary');
                    $result = $wa->openAndLog(auth()->user(), $record, 'polish_confirmation', $phoneChoice, $data['confirmation_note'] ?? null);

                    if ($result['url'] === null) {
                        Notification::make()
                            ->title('Polished photos saved, but Valid WhatsApp number not found')
                            ->danger()
                            ->send();
                    } else {
                        $waUrl = $result['url'];
                        $this->js('window.open('.json_encode($waUrl).', "_blank", "noopener,noreferrer");');

                        Notification::make()
                            ->title('Polished photos saved! Opening WhatsApp...')
                            ->body('Tap Open WhatsApp below if your browser blocked the popup.')
                            ->actions([
                                Action::make('open_whatsapp_confirm')
                                    ->label('Open WhatsApp')
                                    ->button()
                                    ->color('success')
                                    ->url($waUrl, shouldOpenInNewTab: true),
                            ])
                            ->persistent()
                            ->success()
                            ->send();
                    }

                    $this->refreshFormData(['customer_confirmation_sent_at']);
                }),

            Actions\Action::make('mark_ready')
                ->label('Ready to Deliver')
                ->color('info')
                ->icon('heroicon-o-truck')
                ->requiresConfirmation()
                ->modalHeading('Mark Ready to Deliver')
                ->modalDescription('Are you sure finishing is complete and this order is Ready to Deliver?')
                ->modalSubmitActionLabel('Confirm')
                ->visible(fn (Order $record): bool => Gate::allows('markReadyToDelivery', $record))
                ->action(function (Order $record): void {
                    app(OrderWorkflowService::class)->markReadyToDelivery(auth()->user(), $record);

                    Notification::make()
                        ->title('Order marked Ready to Deliver.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['internal_status']);
                }),

            $this->makeWhatsappAction(
                name: 'notify_ready_whatsapp',
                label: 'Notify Customer Ready (WhatsApp)',
                messageType: 'ready_to_deliver',
                visibleFn: fn (Order $record): bool => WhatsappMessageService::canUse(auth()->user())
                    && $record->internal_status === OrderStatus::ReadyToDelivery,
                color: 'success',
                icon: 'heroicon-o-chat-bubble-oval-left-ellipsis',
            ),

            Actions\Action::make('mark_delivered')
                ->label('Mark as Delivered')
                ->color('success')
                ->icon('heroicon-o-check-badge')
                ->visible(fn (Order $record): bool => Gate::allows('markDelivered', $record))
                ->requiresConfirmation()
                ->modalHeading('Mark Order as Delivered')
                ->modalDescription(function (Order $record): string {
                    if (bccomp((string) $record->due_amount, '0.00', 2) > 0) {
                        $formattedDue = ErpMoney::format($record->due_amount);

                        return "Remaining due {$formattedDue} will be automatically recorded as collected (Cash) and the ALL PAID invoice will be generated. Are you sure this order has been delivered?";
                    }

                    return 'Are you sure this order has been delivered?';
                })
                ->modalSubmitActionLabel('Confirm')
                ->modalCancelActionLabel('Cancel')
                ->action(function (Order $record): void {
                    try {
                        app(OrderWorkflowService::class)->markDelivered(auth()->user(), $record, [
                            'delivery_method' => DeliveryMethod::CompanyVan->value,
                            'full_due_confirmed' => true,
                            'due_payment_method' => PaymentMethod::Cash->value,
                        ]);

                        Notification::make()
                            ->title('Order marked Delivered & due automatically settled (ALL PAID).')
                            ->success()
                            ->send();

                        $this->refreshFormData([
                            'internal_status',
                            'total_paid',
                            'due_amount',
                            'payment_status',
                            'delivered_at',
                            'all_paid_invoice_generated_at',
                        ]);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title('Cannot Mark Delivered')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('edit_approved_order')
                ->label('Edit Order')
                ->color('warning')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (Order $record): bool => Gate::allows('editApproved', $record))
                ->fillForm(function (Order $record): array {
                    $record->loadMissing(['items', 'customer']);

                    return [
                        'customer_full_name' => $record->customer?->full_name,
                        'customer_primary_phone' => $record->customer?->primary_phone,
                        'customer_alt_phone' => $record->customer?->alt_phone,
                        'expected_delivery_date' => $record->expected_delivery_date->toDateString(),
                        'delivery_location' => $record->delivery_location,
                        'discount' => (float) $record->discount > 0 ? $record->discount : null,
                        'mattress_price' => (float) $record->mattress_price > 0 ? $record->mattress_price : null,
                        'is_free_delivery' => $record->isFreeDelivery(),
                        'delivery_charge' => $record->isDeliveryNotDecided() ? null : $record->delivery_charge,
                        'items' => $record->items->map(fn ($i) => [
                            'order_item_id' => $i->id,
                            'item_label' => "{$i->model_code_snapshot} — {$i->model_name_snapshot} (Qty {$i->quantity})",
                            'product_id' => $i->product_id,
                            'quantity' => $i->quantity,
                            'unit_price' => $i->unit_price,
                            'wood_type' => $i->wood_type,
                            'polish_color' => $i->polish_color,
                            'size_type' => $i->size_type,
                            'custom_size' => $i->custom_size,
                            'custom_notes' => $i->custom_notes,
                        ])->all(),
                    ];
                })
                ->form(function (Order $record): array {
                    $isFactory = $record->fulfillment_source === FulfillmentSource::Factory;

                    $schema = [
                        Forms\Components\Textarea::make('change_reason')
                            ->label('Change Reason (Required)')
                            ->required()
                            ->rows(2),
                        Forms\Components\Section::make('Customer Details')
                            ->columns(['default' => 1, 'md' => 3])
                            ->schema([
                                Forms\Components\TextInput::make('customer_full_name')
                                    ->label('Customer Name')
                                    ->required()
                                    ->maxLength(255),
                                Forms\Components\TextInput::make('customer_primary_phone')
                                    ->label('Primary Phone')
                                    ->tel()
                                    ->required()
                                    ->maxLength(30),
                                Forms\Components\TextInput::make('customer_alt_phone')
                                    ->label('Secondary Phone (Optional)')
                                    ->tel()
                                    ->nullable()
                                    ->maxLength(30),
                            ]),
                        Forms\Components\DatePicker::make('expected_delivery_date')
                            ->label('Expected Delivery Date')
                            ->required()
                            ->native(false)
                            ->closeOnDateSelection(),
                        Forms\Components\Textarea::make('delivery_location')
                            ->label('Delivery Location')
                            ->rows(2)
                            ->maxLength(500),
                        Forms\Components\Checkbox::make('is_free_delivery')
                            ->label('Free delivery (included in product price)')
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set): void {
                                if ((bool) $state) {
                                    $set('delivery_charge', null);
                                }
                            }),
                        Forms\Components\TextInput::make('delivery_charge')
                            ->label('Delivery Charge (BDT)')
                            ->placeholder(fn (Forms\Get $get): string => (bool) $get('is_free_delivery') ? 'Free' : 'Not decided yet')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->disabled(fn (Forms\Get $get): bool => (bool) $get('is_free_delivery'))
                            ->dehydrated(true)
                            ->dehydrateStateUsing(fn ($state, Forms\Get $get): string => ((bool) $get('is_free_delivery') || ! filled($state)) ? '0.00' : (string) $state)
                            ->afterStateUpdated(function ($state, Forms\Set $set): void {
                                if (filled($state) && is_numeric($state) && (float) $state > 0) {
                                    $set('is_free_delivery', false);
                                }
                            })
                            ->live(onBlur: true),
                    ];

                    if ($isFactory) {
                        $schema[] = Forms\Components\TextInput::make('discount')
                            ->label('Discount (BDT)')
                            ->placeholder('0')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->extraInputAttributes(['inputmode' => 'decimal'])
                            ->dehydrateStateUsing(fn ($state): string => filled($state) ? (string) $state : '0.00');
                        $schema[] = Forms\Components\TextInput::make('mattress_price')
                            ->label('Mattress (optional)')
                            ->prefix('৳')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->placeholder('0')
                            ->extraInputAttributes(['inputmode' => 'decimal'])
                            ->dehydrateStateUsing(fn ($state): string => filled($state) ? (string) $state : '0.00');
                        $schema[] = Forms\Components\Repeater::make('items')
                            ->minItems(1)
                            ->reorderable(false)
                            ->columns(3)
                            ->schema([
                                Forms\Components\Hidden::make('order_item_id'),
                                Forms\Components\Select::make('product_id')
                                    ->label('Model')
                                    ->options(function () use ($record): array {
                                        $existingIds = $record->items->pluck('product_id')->all();

                                        return CatalogCacheService::allProductsCompact()
                                            ->filter(fn (ProductCatalog $p): bool => $p->is_active || in_array($p->id, $existingIds, true))
                                            ->mapWithKeys(fn (ProductCatalog $p): array => [
                                                $p->id => "{$p->model_code} — {$p->model_name}".($p->is_active ? '' : ' (Archived)'),
                                            ])
                                            ->all();
                                    })
                                    ->live()
                                    ->required(),
                                Forms\Components\TextInput::make('quantity')->numeric()->integer()->minValue(1)->required(),
                                Forms\Components\TextInput::make('unit_price')
                                    ->label('Unit Price')
                                    ->placeholder('Enter price')
                                    ->numeric()
                                    ->gt(0)
                                    ->step('0.01')
                                    ->extraInputAttributes(['inputmode' => 'decimal'])
                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Please enter the unit price.',
                                        'gt' => 'Unit price must be greater than 0.',
                                    ])
                                    ->helperText(fn (Forms\Get $get) => OrderResource::unitPriceHelperHtml($get('product_id'), $get('unit_price')))
                                    ->live(onBlur: true),
                                Forms\Components\Select::make('wood_type')
                                    ->label('Wood Type')
                                    ->options([
                                        'Shegun' => 'Shegun',
                                        'Meheguni' => 'Meheguni',
                                    ])
                                    ->placeholder('Select wood type'),
                                Forms\Components\TextInput::make('polish_color')->label('Color / Polish'),
                                Forms\Components\Select::make('size_type')
                                    ->label('Size')
                                    ->options([
                                        'Regular' => 'Regular',
                                        'Custom' => 'Custom',
                                    ])
                                    ->placeholder('Select size')
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Set $set): void {
                                        if ($state !== 'Custom') {
                                            $set('custom_size', null);
                                        }
                                    }),
                                Forms\Components\TextInput::make('custom_size')
                                    ->label('Custom Size')
                                    ->maxLength(150)
                                    ->visible(fn (Forms\Get $get): bool => $get('size_type') === 'Custom')
                                    ->required(fn (Forms\Get $get): bool => $get('size_type') === 'Custom'),
                                Forms\Components\TextInput::make('custom_notes')->label('Custom Notes'),
                            ]);
                    } else {
                        $schema[] = Forms\Components\Placeholder::make('showroom_edit_note')
                            ->label('Showroom Stock Order Rule')
                            ->content('Models, quantities, and prices cannot be changed after showroom stock deduction. Cancel and create a new order to change items.');
                        $schema[] = Forms\Components\Repeater::make('items')
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->schema([
                                Forms\Components\Hidden::make('order_item_id'),
                                Forms\Components\TextInput::make('item_label')
                                    ->label('Model')
                                    ->disabled()
                                    ->dehydrated(false),
                                Forms\Components\TextInput::make('custom_notes')->label('Item Delivery / Custom Notes'),
                            ]);
                    }

                    return $schema;
                })
                ->action(function (Order $record, array $data): void {
                    try {
                        $updated = app(OrderWorkflowService::class)->editApprovedOrder(auth()->user(), $record, $data);

                        Notification::make()
                            ->title("Order updated (R{$updated->revision_no}) & revised invoice generated.")
                            ->success()
                            ->send();

                        $this->record->unsetRelation('customer');
                        $this->record->load('customer');

                        $this->refreshFormData([
                            'revision_no',
                            'sub_total',
                            'discount',
                            'mattress_price',
                            'delivery_charge',
                            'is_free_delivery',
                            'grand_total',
                            'due_amount',
                            'payment_status',
                            'expected_delivery_date',
                            'delivery_location',
                        ]);
                    } catch (InvalidArgumentException|AuthorizationException $e) {
                        Notification::make()->title('Cannot Edit Order')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('cancel_order')
                ->label('Cancel Order')
                ->color('danger')
                ->icon('heroicon-o-x-circle')
                ->visible(fn (Order $record): bool => Gate::allows('cancel', $record))
                ->form(function (Order $record): array {
                    $fields = [
                        Forms\Components\Textarea::make('cancellation_reason')
                            ->label('Cancellation Reason (Required)')
                            ->required()
                            ->rows(3),
                    ];

                    if (! $record->is_payment_verified && bccomp((string) $record->advance_paid, '0.00', 2) > 0) {
                        $fields[] = Forms\Components\Radio::make('unverified_advance_received')
                            ->label('Advance asholei receive hoyechhe?')
                            ->options([
                                '1' => 'Yes — Advance received (keep & forfeit)',
                                '0' => 'No — Not received (clear advance to 0)',
                            ])
                            ->required();
                    }

                    return $fields;
                })
                ->action(function (Order $record, array $data): void {
                    $unverifiedAnswer = array_key_exists('unverified_advance_received', $data)
                        ? ($data['unverified_advance_received'] === '1')
                        : null;

                    try {
                        app(OrderWorkflowService::class)->cancelOrder(
                            auth()->user(),
                            $record,
                            $data['cancellation_reason'],
                            $unverifiedAnswer
                        );

                        Notification::make()
                            ->title('Order cancelled.')
                            ->warning()
                            ->send();

                        $this->refreshFormData([
                            'internal_status',
                            'cancellation_reason',
                            'advance_paid',
                            'total_paid',
                            'due_amount',
                            'payment_status',
                            'is_payment_verified',
                        ]);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title('Cannot Cancel Order')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('raise_servicing')
                ->label('Raise Servicing Ticket')
                ->color('warning')
                ->icon('heroicon-o-wrench')
                ->visible(fn (Order $record): bool => Gate::allows('raiseServicing', $record))
                ->form([
                    Forms\Components\Textarea::make('issue_details')
                        ->label('Issue Details')
                        ->required()
                        ->rows(3),
                    Forms\Components\TextInput::make('servicing_cost')
                        ->label('Servicing Cost (BDT)')
                        ->numeric()
                        ->minValue(0)
                        ->step('0.01')
                        ->default('0.00'),
                    Forms\Components\FileUpload::make('issue_photos')
                        ->label('Issue Photos (Optional)')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                        ->multiple()
                        ->disk('local')
                        ->directory('order-attachments')
                        ->visibility('private')
                        ->maxSize(15360)
                        ->imageResizeTargetWidth('1600'),
                    Forms\Components\Checkbox::make('notify_factory')
                        ->label('Alert Factory Manager')
                        ->default(false),
                ])
                ->action(function (Order $record, array $data): void {
                    app(OrderWorkflowService::class)->openServicingTicket(auth()->user(), $record, $data);

                    Notification::make()
                        ->title('Servicing ticket opened.')
                        ->warning()
                        ->send();

                    $this->refreshFormData(['internal_status']);
                }),

            Actions\Action::make('complete_servicing')
                ->label('Mark Servicing Done')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->visible(fn (Order $record): bool => Gate::allows('completeServicing', $record))
                ->form([
                    Forms\Components\Textarea::make('resolution_notes')
                        ->label('Resolution Notes (Optional)')
                        ->rows(2),
                ])
                ->action(function (Order $record, array $data): void {
                    app(OrderWorkflowService::class)->completeServicingTicket(
                        auth()->user(),
                        $record,
                        $data['resolution_notes'] ?? null
                    );

                    Notification::make()
                        ->title('Servicing completed. Order reverted to Delivered.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['internal_status']);
                }),

            Actions\ActionGroup::make([
                Actions\Action::make('download_invoice')
                    ->label('Download Invoice')
                    ->color('success')
                    ->icon('heroicon-o-printer')
                    ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && $record->latestInvoiceAttachment() !== null)
                    ->url(fn (Order $record): string => route('erp.orders.invoice', $record))
                    ->openUrlInNewTab(),

                $this->makeWhatsappAction(
                    name: 'send_whatsapp',
                    label: 'Send WhatsApp',
                    messageType: 'invoice',
                    visibleFn: fn (Order $record): bool => WhatsappMessageService::canUse(auth()->user())
                        && $record->internal_status->isApprovedOrLater(),
                ),

                $this->makeWhatsappAction(
                    name: 'send_revised_whatsapp',
                    label: 'Send Revised Invoice (WhatsApp)',
                    messageType: 'revised_invoice',
                    visibleFn: fn (Order $record): bool => app(WhatsappMessageService::class)->canShowRevisedButton(auth()->user(), $record),
                    color: 'warning',
                ),

                $this->makeWhatsappAction(
                    name: 'send_all_paid_whatsapp',
                    label: 'Send ALL PAID Invoice (WhatsApp)',
                    messageType: 'all_paid_invoice',
                    visibleFn: fn (Order $record): bool => app(WhatsappMessageService::class)->canShowAllPaidButton(auth()->user(), $record),
                    color: 'success',
                ),

                $this->makeWhatsappAction(
                    name: 'send_servicing_whatsapp',
                    label: 'Servicing Update (WhatsApp)',
                    messageType: null,
                    visibleFn: fn (Order $record): bool => app(WhatsappMessageService::class)->canShowServicingButton(auth()->user(), $record),
                    color: 'info',
                ),

                $this->makeWhatsappAction(
                    name: 'send_cancelled_whatsapp',
                    label: 'Order Cancelled (WhatsApp)',
                    messageType: 'order_cancelled',
                    visibleFn: fn (Order $record): bool => app(WhatsappMessageService::class)->canShowCancelledButton(auth()->user(), $record),
                    color: 'danger',
                ),

                Actions\Action::make('draft_slip')
                    ->label('Draft Order Slip (PDF)')
                    ->color('gray')
                    ->icon('heroicon-o-document-text')
                    ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && ! $record->internal_status->isApprovedOrLater())
                    ->url(fn (Order $record): string => route('erp.orders.draft-slip', $record))
                    ->openUrlInNewTab(),
            ])
                ->label('More actions')
                ->icon('heroicon-m-ellipsis-vertical')
                ->color('gray')
                ->button(),
        ];
    }

    private function makeWhatsappAction(
        string $name,
        string $label,
        ?string $messageType,
        callable $visibleFn,
        string $color = 'success',
        string $icon = 'heroicon-o-chat-bubble-left-right',
    ): Actions\Action {
        return Actions\Action::make($name)
            ->label($label)
            ->color($color)
            ->icon($icon)
            ->visible($visibleFn)
            ->requiresConfirmation(function (Order $record) use ($messageType): bool {
                $wa = app(WhatsappMessageService::class);
                $resolvedType = $messageType ?? $wa->servicingMessageTypeFor($record) ?? 'servicing_opened';

                return $wa->sentStatsFor($record, $resolvedType)['count'] > 0;
            })
            ->form(function (Order $record): array {
                $wa = app(WhatsappMessageService::class);
                if (! $wa->hasAlternatePhone($record)) {
                    return [];
                }

                return [
                    Forms\Components\Radio::make('phone_choice')
                        ->label('Choose Customer WhatsApp Number')
                        ->options($wa->phoneOptions($record))
                        ->default('primary')
                        ->required(),
                ];
            })
            ->modalHeading(function (Order $record) use ($label, $messageType): string {
                $wa = app(WhatsappMessageService::class);
                $resolvedType = $messageType ?? $wa->servicingMessageTypeFor($record) ?? 'servicing_opened';
                $stats = $wa->sentStatsFor($record, $resolvedType);

                return $stats['count'] > 0 ? "Resend: {$label}" : $label;
            })
            ->modalDescription(function (Order $record) use ($messageType): ?string {
                $wa = app(WhatsappMessageService::class);
                $resolvedType = $messageType ?? $wa->servicingMessageTypeFor($record) ?? 'servicing_opened';
                $stats = $wa->sentStatsFor($record, $resolvedType);

                if ($stats['count'] === 0) {
                    return null;
                }

                $times = $stats['count'] === 1 ? '1 time' : "{$stats['count']} times";

                return "Already sent {$times} ({$stats['last_sent_short']}). Send again?";
            })
            ->modalSubmitActionLabel(function (Order $record) use ($messageType): string {
                $wa = app(WhatsappMessageService::class);
                $resolvedType = $messageType ?? $wa->servicingMessageTypeFor($record) ?? 'servicing_opened';

                return $wa->sentStatsFor($record, $resolvedType)['count'] > 0 ? 'Send again' : 'Send';
            })
            ->modalCancelActionLabel('Cancel')
            ->action(function (Order $record, array $data) use ($messageType): void {
                $wa = app(WhatsappMessageService::class);
                $resolvedType = $messageType ?? $wa->servicingMessageTypeFor($record) ?? 'servicing_opened';
                $phoneChoice = (string) ($data['phone_choice'] ?? 'primary');

                $result = $wa->openAndLog(auth()->user(), $record, $resolvedType, $phoneChoice);

                if ($result['url'] === null) {
                    Notification::make()
                        ->title('Valid WhatsApp number not found')
                        ->body('Please update the customer phone number before opening WhatsApp.')
                        ->danger()
                        ->send();

                    return;
                }

                $url = $result['url'];
                $this->js('window.open('.json_encode($url).', "_blank", "noopener,noreferrer");');

                Notification::make()
                    ->title('WhatsApp opened (recorded).')
                    ->body('Tap Open WhatsApp below if your browser blocked the popup.')
                    ->actions([
                        Action::make('open_whatsapp_'.$resolvedType)
                            ->label('Open WhatsApp')
                            ->button()
                            ->color('success')
                            ->url($url, shouldOpenInNewTab: true),
                    ])
                    ->persistent()
                    ->success()
                    ->send();

                $record->unsetRelation('whatsappLogs');
                $this->refreshFormData(['whatsapp_sent_at']);
            });
    }

    /**
     * Resolve the single primary CTA button for the current status and role.
     *
     * @return array{type: 'action'|'url', target: string, label: string, tone: string, new_tab?: bool}|null
     */
    public function getPrimaryAction(): ?array
    {
        /** @var Order $order */
        $order = $this->record;
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        // 1. Showroom Manager & Super Admin (post-production) primary flow
        if (in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)) {
            if (Gate::allows('verifyPayment', $order) && ! $order->is_payment_verified) {
                return ['type' => 'action', 'target' => 'verify_payment', 'label' => 'Verify Payment', 'tone' => 'primary'];
            }
            if (Gate::allows('approve', $order)) {
                return ['type' => 'action', 'target' => 'approve_order', 'label' => 'Approve Order', 'tone' => 'success'];
            }
            if (Gate::allows('startPolish', $order)) {
                return ['type' => 'action', 'target' => 'start_polish', 'label' => 'Start Polish', 'tone' => 'primary'];
            }
            if (Gate::allows('verifyShowroomQc', $order)) {
                return ['type' => 'action', 'target' => 'showroom_quality_check', 'label' => 'Verify Showroom QC', 'tone' => 'success'];
            }
            if (Gate::allows('markReadyToDelivery', $order)) {
                return ['type' => 'action', 'target' => 'mark_ready', 'label' => 'Mark Ready to Deliver', 'tone' => 'primary'];
            }
            if (Gate::allows('markDelivered', $order)) {
                return ['type' => 'action', 'target' => 'mark_delivered', 'label' => 'Mark as Delivered', 'tone' => 'success'];
            }
            if (Gate::allows('completeServicing', $order)) {
                return ['type' => 'action', 'target' => 'complete_servicing', 'label' => 'Complete Servicing', 'tone' => 'success'];
            }
            if (app(WhatsappMessageService::class)->canShowAllPaidButton($user, $order)) {
                return ['type' => 'action', 'target' => 'send_all_paid_whatsapp', 'label' => 'Send ALL PAID Invoice', 'tone' => 'success'];
            }

            if ($user->isRole(UserRole::ShowroomManager)) {
                return null;
            }
        }

        // 2. Factory Manager primary flow
        if ($user->isRole(UserRole::FactoryManager)) {
            if (Gate::allows('markUnderstood', $order)) {
                return ['type' => 'action', 'target' => 'mark_factory_understood', 'label' => 'Order Understood', 'tone' => 'primary'];
            }
            if (Gate::allows('confirmProduction', $order)) {
                return ['type' => 'action', 'target' => 'confirm_production', 'label' => 'Start Production', 'tone' => 'primary'];
            }
            if (Gate::allows('markProductionDone', $order)) {
                return ['type' => 'action', 'target' => 'mark_production_done', 'label' => 'Production Done', 'tone' => 'success'];
            }
            if (Gate::allows('verifyFactoryQc', $order)) {
                return ['type' => 'action', 'target' => 'verify_factory_qc', 'label' => 'QC Verify', 'tone' => 'success'];
            }
            if ($this->hasUnacknowledgedFactoryAlert()) {
                return ['type' => 'action', 'target' => 'acknowledge_factory_alert', 'label' => 'Acknowledge Update', 'tone' => 'primary'];
            }

            return null;
        }

        // 3. Sales Manager primary flow
        if ($user->isRole(UserRole::SalesManager)) {
            if (Gate::allows('resubmit', $order)) {
                return ['type' => 'action', 'target' => 'resubmit_order', 'label' => 'Resubmit for Approval', 'tone' => 'primary'];
            }
            if (Gate::allows('update', $order)) {
                return ['type' => 'url', 'target' => OrderResource::getUrl('edit', ['record' => $order]), 'label' => 'Edit Order', 'tone' => 'primary'];
            }

            return null;
        }

        // 4. Admin / Super Admin
        if (app(WhatsappMessageService::class)->canShowAllPaidButton($user, $order)) {
            return ['type' => 'action', 'target' => 'send_all_paid_whatsapp', 'label' => 'Send ALL PAID Invoice', 'tone' => 'success'];
        }
        if ($order->latestInvoiceAttachment() !== null) {
            return ['type' => 'url', 'target' => route('erp.orders.invoice', $order), 'label' => 'Download Invoice', 'tone' => 'primary', 'new_tab' => true];
        }

        return null;
    }

    /**
     * Secondary actions placed inside the single top-bar "⋮ More" menu.
     *
     * @return array<int, array{type: 'action'|'url', target: string, label: string, tone?: string, new_tab?: bool}>
     */
    public function getMoreMenuActions(?array $primary): array
    {
        /** @var Order $order */
        $order = $this->record;
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        $primaryTarget = $primary['target'] ?? null;
        $isFactory = $user->isRole(UserRole::FactoryManager);
        $items = [];

        $pushAction = static function (string $name, string $label, string $tone = 'default') use (&$items, $primaryTarget): void {
            if ($primaryTarget !== $name) {
                $items[] = ['type' => 'action', 'target' => $name, 'label' => $label, 'tone' => $tone];
            }
        };

        $pushAction('short_summary', 'Short Summary');

        if (Gate::allows('update', $order) && $primaryTarget !== OrderResource::getUrl('edit', ['record' => $order])) {
            $items[] = ['type' => 'url', 'target' => OrderResource::getUrl('edit', ['record' => $order]), 'label' => 'Edit Order'];
        }
        if (Gate::allows('verifyPayment', $order) && ! $order->is_payment_verified) {
            $pushAction('verify_payment', 'Verify Payment');
        }
        if (Gate::allows('approve', $order)) {
            $pushAction('approve_order', 'Approve Order');
        }
        if (Gate::allows('requestCorrection', $order)) {
            $pushAction('request_correction', 'Request Correction', 'danger');
        }
        if (Gate::allows('resubmit', $order)) {
            $pushAction('resubmit_order', 'Resubmit for Approval');
        }
        if (Gate::allows('sendCustomerConfirmation', $order)) {
            $pushAction('send_customer_confirmation', 'Send Polish Photos (Customer)');
        }
        if (Gate::allows('editApproved', $order)) {
            $pushAction('edit_approved_order', 'Edit Approved Order');
        }
        if (! $isFactory && $order->latestInvoiceAttachment() !== null) {
            $invoiceUrl = route('erp.orders.invoice', $order);
            if ($primaryTarget !== $invoiceUrl) {
                $items[] = ['type' => 'url', 'target' => $invoiceUrl, 'label' => 'Download Invoice (PDF)', 'new_tab' => true];
            }
            $items[] = ['type' => 'url', 'target' => route('erp.orders.invoice', ['order' => $order, 'print' => 1]), 'label' => 'Print Memo (with signatures)', 'new_tab' => true];
        }
        if ($this->canMarkInvoiceSentStatus()) {
            $invStatus = $this->getInvoiceDeliveryStatus();
            if (($invStatus['state'] ?? 'not_sent') !== 'sent') {
                $items[] = ['type' => 'wire', 'target' => 'markInvoiceAsSent', 'label' => 'Mark invoice as sent'];
            } else {
                $items[] = ['type' => 'wire', 'target' => 'markInvoiceAsNotSent', 'label' => 'Mark invoice as not sent'];
            }
        }
        if (! $isFactory && ! $order->internal_status->isApprovedOrLater()) {
            $items[] = ['type' => 'url', 'target' => route('erp.orders.draft-slip', $order), 'label' => 'Draft Order Slip (PDF)', 'new_tab' => true];
        }
        if (Gate::allows('raiseServicing', $order)) {
            $pushAction('raise_servicing', 'Raise Servicing Ticket');
        }
        if (Gate::allows('completeServicing', $order)) {
            $pushAction('complete_servicing', 'Complete Servicing');
        }
        if (Gate::allows('cancel', $order)) {
            $pushAction('cancel_order', 'Cancel Order', 'danger');
        }
        if (Gate::allows('softDeleteOrder', $order)) {
            $pushAction('super_admin_delete', 'Delete Order', 'danger');
        } elseif (Gate::allows('delete', $order)) {
            $pushAction('delete', 'Delete Order', 'danger');
        }

        return $items;
    }

    public function hasUnacknowledgedFactoryAlert(): bool
    {
        /** @var Order $order */
        $order = $this->record;
        if (! Gate::allows('acknowledgeFactoryAlert', $order)) {
            return false;
        }

        return ($order->internal_status === OrderStatus::Cancelled && $order->stop_work_acknowledged_at === null)
            || $order->changeRequests()->whereNull('factory_acknowledged_at')->exists();
    }

    /**
     * Compact progress stepper:
     * - Factory: Approved -> Production -> Polish -> Ready -> Delivered
     * - Showroom stock: Approved -> Ready -> Delivered
     *
     * @return array<int, array{label: string, state: 'done'|'current'|'upcoming', date: ?string}>
     */
    public function getProgressSteps(): array
    {
        /** @var Order $order */
        $order = $this->record;
        $status = $order->internal_status;
        $isShowroomStock = $order->fulfillment_source === FulfillmentSource::ShowroomStock;

        $fmtShort = static fn ($dt): ?string => $dt ? ErpDate::toDhaka($dt)->format('d M') : null;

        if ($isShowroomStock) {
            $currentIdx = match ($status) {
                OrderStatus::PendingApproval, OrderStatus::CorrectionNeeded => -1,
                OrderStatus::OrderApproved => 0,
                OrderStatus::ReadyToDelivery => 1,
                OrderStatus::Delivered, OrderStatus::ServicingRequired => 2,
                default => -1,
            };

            $defs = [
                ['label' => 'Approved', 'date' => $fmtShort($order->approved_at)],
                ['label' => 'Ready', 'date' => $status === OrderStatus::ReadyToDelivery ? $fmtShort($order->updated_at) : null],
                ['label' => 'Delivered', 'date' => $fmtShort($order->delivered_at)],
            ];
        } else {
            $currentIdx = match ($status) {
                OrderStatus::PendingApproval, OrderStatus::CorrectionNeeded => -1,
                OrderStatus::OrderApproved => 0,
                OrderStatus::InProduction, OrderStatus::ProductionDone => 1,
                OrderStatus::PolishRunning => 2,
                OrderStatus::ReadyToDelivery => 3,
                OrderStatus::Delivered, OrderStatus::ServicingRequired => 4,
                default => -1,
            };

            $defs = [
                ['label' => 'Approved', 'date' => $fmtShort($order->approved_at)],
                ['label' => 'Production', 'date' => $fmtShort($order->factory_qc_verified_at ?? $order->factory_understood_at)],
                ['label' => 'Polish', 'date' => $fmtShort($order->showroom_qc_verified_at)],
                ['label' => 'Ready', 'date' => $status === OrderStatus::ReadyToDelivery ? $fmtShort($order->updated_at) : null],
                ['label' => 'Delivered', 'date' => $fmtShort($order->delivered_at)],
            ];
        }

        $isDeliveredComplete = in_array($status, [OrderStatus::Delivered, OrderStatus::ServicingRequired], true);

        $steps = [];
        foreach ($defs as $idx => $def) {
            if ($currentIdx === -1) {
                $state = 'upcoming';
            } elseif ($idx < $currentIdx || ($isDeliveredComplete && $idx === $currentIdx)) {
                $state = 'done';
            } elseif ($idx === $currentIdx) {
                $state = 'current';
            } else {
                $state = 'upcoming';
            }

            $steps[] = [
                'label' => $def['label'],
                'state' => $state,
                'date' => $def['date'],
            ];
        }

        return $steps;
    }

    /**
     * Status-relevant compact WhatsApp rows with sent count, last sent meta, and Share PDF support.
     *
     * @return array<int, array{action: string, label: string, type: string, sent_count: int, sent_meta: ?string, has_pdf: bool}>
     */
    public function getCompactWhatsappRows(): array
    {
        /** @var Order $order */
        $order = $this->record;
        $user = auth()->user();
        if (! $user || ! WhatsappMessageService::canUse($user)) {
            return [];
        }

        $wa = app(WhatsappMessageService::class);
        $status = $order->internal_status;
        $hasInvoicePdf = $order->internal_status->isApprovedOrLater() && $order->internal_status !== OrderStatus::Cancelled;
        $rows = [];

        if ($wa->canShowAllPaidButton($user, $order)) {
            $rows[] = ['action' => 'send_all_paid_whatsapp', 'label' => 'ALL PAID invoice', 'type' => 'all_paid_invoice', 'has_pdf' => $hasInvoicePdf];
        }
        if ($status === OrderStatus::ReadyToDelivery) {
            $rows[] = ['action' => 'notify_ready_whatsapp', 'label' => 'Notify ready', 'type' => 'ready_to_deliver', 'has_pdf' => $hasInvoicePdf];
        }
        if ($wa->canShowRevisedButton($user, $order)) {
            $rows[] = ['action' => 'send_revised_whatsapp', 'label' => 'Revised invoice', 'type' => 'revised_invoice', 'has_pdf' => $hasInvoicePdf];
        }
        $servicingType = $wa->servicingMessageTypeFor($order);
        if ($servicingType !== null) {
            $rows[] = [
                'action' => 'send_servicing_whatsapp',
                'label' => $servicingType === 'servicing_opened' ? 'Servicing received' : 'Servicing completed',
                'type' => $servicingType,
                'has_pdf' => false,
            ];
        }
        if ($wa->canShowCancelledButton($user, $order)) {
            $rows[] = ['action' => 'send_cancelled_whatsapp', 'label' => 'Order cancelled', 'type' => 'order_cancelled', 'has_pdf' => false];
        }
        // Standard invoice link for active non-delivered orders (avoid clutter when ALL PAID already shown)
        if ($status->isApprovedOrLater() && ! in_array($status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
            $rows[] = ['action' => 'send_whatsapp', 'label' => 'Order invoice', 'type' => 'invoice', 'has_pdf' => $hasInvoicePdf];
        } elseif ($status === OrderStatus::Delivered && ! $wa->canShowAllPaidButton($user, $order)) {
            $rows[] = ['action' => 'send_whatsapp', 'label' => 'Order invoice', 'type' => 'invoice', 'has_pdf' => $hasInvoicePdf];
        }

        return array_map(static function (array $r) use ($wa, $order): array {
            $stats = $wa->sentStatsFor($order, $r['type']);

            return [
                'action' => $r['action'],
                'label' => $r['label'],
                'type' => $r['type'],
                'sent_count' => $stats['count'],
                'sent_meta' => $stats['count'] > 0 ? "{$stats['last_sent_dhaka']} · {$stats['last_by']}" : null,
                'has_pdf' => $r['has_pdf'],
            ];
        }, $rows);
    }

    public function logWhatsappPdfAction(string $action = 'pdf_share'): void
    {
        $user = auth()->user();
        abort_unless(WhatsappMessageService::canUse($user), 403);

        /** @var Order $order */
        $order = $this->record;
        app(WhatsappMessageService::class)->logPdfShare($user, $order, $action);
        $order->unsetRelation('whatsappLogs');
    }

    /**
     * QC & Order Info rows — hides empty values (zero "—" rows) and fixes showroom_stock & finished-order states.
     *
     * @return array<int, array{label: string, value: string, tone?: string}>
     */
    public function getOrderInfoRows(): array
    {
        /** @var Order $order */
        $order = $this->record;
        $isFactory = auth()->user()?->isRole(UserRole::FactoryManager) === true;
        $isShowroomStock = $order->fulfillment_source === FulfillmentSource::ShowroomStock;
        $isFinished = in_array($order->internal_status, [OrderStatus::Delivered, OrderStatus::Cancelled], true);

        $rows = [
            ['label' => 'Fulfillment source', 'value' => $order->fulfillment_source->label()],
        ];

        if ($order->salesManager?->name) {
            $rows[] = ['label' => 'Order taken by', 'value' => $order->salesManager->name];
        }
        if ($order->approved_at) {
            $rows[] = ['label' => 'Approved at', 'value' => ErpDate::formatDhaka($order->approved_at, 'd M Y, g:i A')];
        }
        if ($order->expected_delivery_date) {
            $rows[] = [
                'label' => 'Expected delivery',
                'value' => Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->format('d M Y'),
            ];
        }
        if ($order->delivered_at) {
            $rows[] = ['label' => 'Delivered at', 'value' => ErpDate::formatDhaka($order->delivered_at, 'd M Y, g:i A')];
        }
        if (! $isShowroomStock && filled($order->karigor_name)) {
            $rows[] = ['label' => 'Karigor', 'value' => (string) $order->karigor_name];
        }

        // Fixed QC Display: showroom_stock -> "Not required"; finished orders without QC -> "Completed" / "Not recorded" instead of misleading "Pending QC"
        if ($isShowroomStock) {
            $rows[] = ['label' => 'Showroom QC', 'value' => 'Not required', 'tone' => 'muted'];
        } else {
            if ($order->factory_qc_verified_at) {
                $qcBy = $order->factoryQcVerifiedBy?->name ? ' by '.$order->factoryQcVerifiedBy->name : '';
                $rows[] = [
                    'label' => 'Factory QC',
                    'value' => 'Quality Verified'.$qcBy.' · '.ErpDate::formatDhaka($order->factory_qc_verified_at, 'd M Y, g:i A'),
                    'tone' => 'emerald',
                ];
            } elseif (! $isFinished && in_array($order->internal_status, [OrderStatus::OrderApproved, OrderStatus::InProduction], true)) {
                $rows[] = ['label' => 'Factory QC', 'value' => 'Pending QC', 'tone' => 'amber'];
            }

            if ($order->showroom_qc_verified_at) {
                $rows[] = [
                    'label' => 'Showroom QC',
                    'value' => 'Quality Verified · '.ErpDate::formatDhaka($order->showroom_qc_verified_at, 'd M Y, g:i A'),
                    'tone' => 'emerald',
                ];
            } elseif (! $isFinished && in_array($order->internal_status, [OrderStatus::ProductionDone, OrderStatus::PolishRunning], true)) {
                $rows[] = ['label' => 'Showroom QC', 'value' => 'Pending QC', 'tone' => 'amber'];
            }
        }

        if (! $isFactory && bccomp((string) $order->advance_paid, '0.00', 2) > 0) {
            $rows[] = [
                'label' => 'Payment verified',
                'value' => $order->is_payment_verified ? 'Verified' : ($isFinished ? 'Not verified' : 'Pending verification'),
                'tone' => $order->is_payment_verified ? 'emerald' : 'amber',
            ];
        }

        return $rows;
    }

    public function itemThumbnailUrl(OrderItem $item): ?string
    {
        // Main product image priority: 1) Product Sample photo, 2) Catalog Model image.
        // Never use Colour Sample as the main product image.
        $productSampleAtt = $item->attachments->first(
            fn ($a) => $a->attachment_type->value === 'product_sample_photo'
        );
        if ($productSampleAtt) {
            return route('erp.attachments.show', ['attachment' => $productSampleAtt, 'thumb' => 1]);
        }

        $raw = trim((string) ($item->product?->thumbnail_url ?? ''));
        if ($raw === '') {
            return null;
        }

        $clean = ltrim($raw, '/');
        $thumb = ImageOptimizationService::thumbnailPathFor($clean);

        return '/storage/'.(Storage::disk('public')->exists($thumb) ? $thumb : $clean);
    }

    public function itemSpecsChips(OrderItem $item): array
    {
        $chips = [];
        if (filled($item->wood_type)) {
            $chips[] = (string) $item->wood_type;
        }
        if (filled($item->polish_color)) {
            $chips[] = (string) $item->polish_color;
        }
        if ($item->size_type === 'Custom' && filled($item->custom_size)) {
            $chips[] = 'Size: '.$item->custom_size;
        } elseif (filled($item->size_type)) {
            $chips[] = (string) $item->size_type;
        }
        if (filled($item->custom_notes)) {
            $chips[] = (string) $item->custom_notes;
        }

        return $chips;
    }

    public function overdueDays(): int
    {
        /** @var Order $order */
        $order = $this->record;
        if (! $order->expected_delivery_date) {
            return 0;
        }

        if (! in_array($order->internal_status, [
            OrderStatus::OrderApproved,
            OrderStatus::InProduction,
            OrderStatus::ProductionDone,
            OrderStatus::PolishRunning,
            OrderStatus::ReadyToDelivery,
        ], true)) {
            return 0;
        }

        $today = ErpDate::nowDhaka()->startOfDay();
        $expected = Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();

        return $expected->lt($today) ? (int) $expected->diffInDays($today) : 0;
    }

    public function statusTone(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::PendingApproval => 'amber',
            OrderStatus::CorrectionNeeded => 'rose',
            OrderStatus::OrderApproved => 'blue',
            OrderStatus::InProduction => 'indigo',
            OrderStatus::ProductionDone => 'violet',
            OrderStatus::PolishRunning => 'sky',
            OrderStatus::ReadyToDelivery => 'teal',
            OrderStatus::Delivered => 'emerald',
            OrderStatus::ServicingRequired => 'orange',
            OrderStatus::Cancelled => 'stone',
        };
    }

    public function paymentTone(PaymentStatus $status): string
    {
        return match ($status) {
            PaymentStatus::AllPaid => 'emerald',
            PaymentStatus::PartialPaid => 'amber',
            default => 'stone',
        };
    }

    public function formatMoney(float|int|string|null $amount): string
    {
        return ErpMoney::format($amount);
    }

    public function telUrl(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits !== '' ? 'tel:'.$digits : null;
    }

    public function whatsappUrl(?string $phone): ?string
    {
        return WhatsappLink::buildUrl($phone);
    }
}
