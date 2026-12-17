<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Services\CatalogCacheService;
use App\Services\NotificationService;
use App\Services\OrderWorkflowService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->eagerLoadOrderRelations();

        if (auth()->user() && $this->record instanceof Order) {
            app(NotificationService::class)->markEntitiesReadForUser(
                auth()->user(),
                ['order', 'change_request', 'servicing'],
                $this->record->id
            );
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

        $this->record->loadMissing([
            'customer',
            'salesManager',
            'showroomManager',
            'factoryQcVerifiedBy',
            'showroomQcVerifiedBy',
            'customerConfirmationSentBy',
            'items.attachments',
            'items.product',
            'attachments',
            'paymentTransactions',
            'deliveryRecord',
            'statusHistory.changedBy',
            'revisions.sender',
            'changeRequests',
            'servicingTickets',
        ]);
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
                ->visible(fn (Order $record): bool => Gate::allows('delete', $record))
                ->using(fn (Order $record): bool => app(OrderWorkflowService::class)->deleteOrderBeforeApproval(auth()->user(), $record))
                ->successRedirectUrl(OrderResource::getUrl('index')),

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
                ->modalDescription(fn (Order $record): string => "Approving {$record->invoice_no} will lock Sales edits, generate the Invoice PDF with QR code, and route to {$record->fulfillment_source->label()}.")
                ->visible(fn (Order $record): bool => Gate::allows('approve', $record))
                ->action(function (Order $record): void {
                    try {
                        $approved = app(OrderWorkflowService::class)->approveOrder(auth()->user(), $record);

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
                ->modalDescription('Verify product quality before moving this order straight to Production Done.')
                ->modalSubmitActionLabel('Verify Quality & Mark Done')
                ->form([
                    Forms\Components\Checkbox::make('factory_qc_verified')
                        ->label('Quality Check Verified — Dimensions, wood & build approved')
                        ->accepted()
                        ->required(),
                ])
                ->action(function (Order $record, array $data): void {
                    app(OrderWorkflowService::class)->markProductionDone(
                        auth()->user(),
                        $record,
                        [],
                        (bool) ($data['factory_qc_verified'] ?? false)
                    );

                    Notification::make()
                        ->title('Quality Verified & Production marked Done.')
                        ->success()
                        ->send();

                    $this->refreshFormData([
                        'internal_status',
                        'production_done_at',
                        'factory_qc_verified_at',
                    ]);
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

                    $waUrl = $service->buildWhatsappConfirmationUrl($record, $data['confirmation_note'] ?? null);

                    Notification::make()
                        ->title('Polished photos saved! Ready to send on WhatsApp.')
                        ->body('Tap Open WhatsApp to send the confirmation message and photo link to the customer.')
                        ->actions([
                            Action::make('open_whatsapp_confirm')
                                ->label('Open WhatsApp')
                                ->url($waUrl, shouldOpenInNewTab: true),
                        ])
                        ->success()
                        ->send();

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

            Actions\Action::make('notify_ready_whatsapp')
                ->label('Notify Customer Ready (WhatsApp)')
                ->color('success')
                ->icon('heroicon-o-chat-bubble-oval-left-ellipsis')
                ->visible(fn (Order $record): bool => auth()->user()?->isRole(UserRole::ShowroomManager) === true && $record->internal_status === OrderStatus::ReadyToDelivery)
                ->url(fn (Order $record): string => app(OrderWorkflowService::class)->buildWhatsappReadyUrl($record))
                ->openUrlInNewTab(),

            Actions\Action::make('collect_due')
                ->label('Collect Due')
                ->color('warning')
                ->icon('heroicon-o-banknotes')
                ->visible(fn (Order $record): bool => Gate::allows('collectDue', $record))
                ->form(fn (Order $record): array => [
                    Forms\Components\Placeholder::make('due_info')
                        ->label('Remaining Due')
                        ->content('BDT '.number_format((float) $record->due_amount, 2)),
                    Forms\Components\TextInput::make('amount')
                        ->label('Amount Collected (BDT)')
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue((float) $record->due_amount)
                        ->step('0.01')
                        ->default((string) $record->due_amount),
                    Forms\Components\Select::make('payment_method')
                        ->label('Payment Method')
                        ->options(collect(PaymentMethod::cases())->mapWithKeys(fn (PaymentMethod $m) => [$m->value => $m->label()]))
                        ->required(),
                    Forms\Components\TextInput::make('reference_note')
                        ->label('Reference / TrxID (Optional)')
                        ->maxLength(255),
                ])
                ->action(function (Order $record, array $data): void {
                    try {
                        $updated = app(OrderWorkflowService::class)->collectPreDeliveryDue(
                            auth()->user(),
                            $record,
                            $data['amount'],
                            $data['payment_method'],
                            $data['reference_note'] ?? null
                        );

                        Notification::make()
                            ->title('Due payment recorded.')
                            ->body('Remaining due: BDT '.number_format((float) $updated->due_amount, 2))
                            ->success()
                            ->send();

                        $this->refreshFormData(['total_paid', 'due_amount', 'payment_status', 'all_paid_invoice_generated_at']);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title('Cannot Collect Due')->body($e->getMessage())->danger()->send();
                    }
                }),

            Actions\Action::make('mark_delivered')
                ->label('Mark as Delivered')
                ->color('success')
                ->icon('heroicon-o-check-badge')
                ->visible(fn (Order $record): bool => Gate::allows('markDelivered', $record))
                ->requiresConfirmation()
                ->modalHeading('Mark Order as Delivered')
                ->modalDescription(function (Order $record): string {
                    if (bccomp((string) $record->due_amount, '0.00', 2) > 0) {
                        $formattedDue = number_format((float) $record->due_amount, 2);

                        return "Remaining due BDT {$formattedDue} will be recorded as collected (Cash) and the ALL PAID invoice generated. Are you sure this order has been delivered?";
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
                            ->title('Order marked Delivered & ALL PAID invoice generated.')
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
                    $record->loadMissing('items');

                    return [
                        'expected_delivery_date' => $record->expected_delivery_date->toDateString(),
                        'delivery_location' => $record->delivery_location,
                        'discount' => $record->discount,
                        'delivery_charge' => $record->delivery_charge,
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
                        Forms\Components\DatePicker::make('expected_delivery_date')
                            ->label('Expected Delivery Date')
                            ->required()
                            ->native(false)
                            ->closeOnDateSelection(),
                        Forms\Components\Textarea::make('delivery_location')
                            ->label('Delivery Location')
                            ->rows(2)
                            ->maxLength(500),
                    ];

                    if ($isFactory) {
                        $schema[] = Forms\Components\TextInput::make('discount')
                            ->label('Discount (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->required();
                        $schema[] = Forms\Components\TextInput::make('delivery_charge')
                            ->label('Delivery Charge (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->required();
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
                                    ->required(),
                                Forms\Components\TextInput::make('quantity')->numeric()->integer()->minValue(1)->required(),
                                Forms\Components\TextInput::make('unit_price')->numeric()->minValue(0)->step('0.01')->required(),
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

                        $this->refreshFormData([
                            'revision_no',
                            'sub_total',
                            'discount',
                            'delivery_charge',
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

            Actions\Action::make('download_invoice')
                ->label('Download Invoice')
                ->color('success')
                ->icon('heroicon-o-printer')
                ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && $record->latestInvoiceAttachment() !== null)
                ->url(fn (Order $record): string => route('erp.orders.invoice', $record))
                ->openUrlInNewTab(),

            Actions\Action::make('send_whatsapp')
                ->label('Send WhatsApp')
                ->color('success')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->visible(fn (Order $record): bool => auth()->user()?->isRole(UserRole::ShowroomManager) === true && $record->internal_status->isApprovedOrLater())
                ->action(function (Order $record): void {
                    $service = app(OrderWorkflowService::class);
                    $service->markWhatsappSent(auth()->user(), $record);
                    $url = $service->buildWhatsappInvoiceUrl($record);

                    Notification::make()
                        ->title('WhatsApp dispatch recorded.')
                        ->body('Click below if WhatsApp did not open automatically.')
                        ->actions([
                            Action::make('open_whatsapp')
                                ->label('Open WhatsApp')
                                ->url($url, shouldOpenInNewTab: true),
                        ])
                        ->success()
                        ->send();

                    $this->refreshFormData(['whatsapp_sent_at']);
                }),

            Actions\Action::make('draft_slip')
                ->label('Draft Order Slip (PDF)')
                ->color('gray')
                ->icon('heroicon-o-document-text')
                ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && ! $record->internal_status->isApprovedOrLater())
                ->url(fn (Order $record): string => route('erp.orders.draft-slip', $record))
                ->openUrlInNewTab(),
        ];
    }
}
