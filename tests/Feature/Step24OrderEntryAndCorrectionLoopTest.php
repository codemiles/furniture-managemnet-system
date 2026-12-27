<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RevisionActionType;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderCalculationService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class Step24OrderEntryAndCorrectionLoopTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label(),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    private function seedCatalogAndCustomer(User $sales): array
    {
        $p1 = ProductCatalog::query()->create([
            'model_code' => 'SOFA-201',
            'model_name' => 'Teak 3-Seater Sofa',
            'category' => 'Sofa',
            'standard_price' => '30000.00',
            'default_wood_type' => 'Segun / Teak',
            'default_polish_color' => 'Natural Lacquer',
            'is_active' => true,
        ]);

        $p2 = ProductCatalog::query()->create([
            'model_code' => 'TABLE-105',
            'model_name' => 'Center Table',
            'category' => 'Others',
            'standard_price' => '8500.00',
            'default_wood_type' => 'Segun / Teak',
            'default_polish_color' => 'Teak Gloss',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0001',
            'full_name' => 'Tariqul Islam',
            'primary_phone' => '01711223344',
            'street_address' => 'House 7, Road 2',
            'area_thana' => 'Gulshan',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        return [$p1, $p2, $customer];
    }

    public function test_order_calculation_service_computes_exact_totals_and_payment_status(): void
    {
        $calc = app(OrderCalculationService::class);

        $unpaid = $calc->calculate([
            ['quantity' => 2, 'unit_price' => '15000.50'],
            ['quantity' => 1, 'unit_price' => '5000.00'],
        ], discount: '1000.00', deliveryCharge: '800.00', advancePaid: '0');

        $this->assertSame('35001.00', $unpaid['sub_total']);
        $this->assertSame('34801.00', $unpaid['grand_total']);
        $this->assertSame('34801.00', $unpaid['due_amount']);
        $this->assertSame(PaymentStatus::Unpaid, $unpaid['payment_status']);

        $partial = $calc->calculate([
            ['quantity' => 1, 'unit_price' => '10000.00'],
        ], discount: '0', deliveryCharge: '500.00', advancePaid: '4000.00');
        $this->assertSame('10500.00', $partial['grand_total']);
        $this->assertSame('6500.00', $partial['due_amount']);
        $this->assertSame(PaymentStatus::PartialPaid, $partial['payment_status']);

        $full = $calc->calculate([
            ['quantity' => 1, 'unit_price' => '10000.00'],
        ], discount: '0', deliveryCharge: '500.00', advancePaid: '10500.00');
        $this->assertSame('0.00', $full['due_amount']);
        $this->assertSame(PaymentStatus::AllPaid, $full['payment_status']);

        $forfeited = $calc->calculate([
            ['quantity' => 1, 'unit_price' => '10000.00'],
        ], discount: '0', deliveryCharge: '0', advancePaid: '3000.00', isForfeited: true);
        $this->assertSame(PaymentStatus::Forfeited, $forfeited['payment_status']);
    }

    public function test_only_sales_manager_can_create_orders_and_edit_before_approval(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $this->actingAs($admin)->get('/erp/orders/create')->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/orders/create')->assertOk();
        $this->flushSession();
        $this->actingAs($factory)->get('/erp/orders/create')->assertForbidden();
        $this->flushSession();

        [$p1, $p2, $customer] = $this->seedCatalogAndCustomer($sales);

        Livewire::actingAs($sales)
            ->test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(12)->toDateString(),
                'delivery_location' => 'House 7, Road 2, Gulshan, Dhaka',
                'items' => [
                    [
                        'product_id' => $p1->id,
                        'quantity' => 1,
                        'unit_price' => '30000.00',
                        'wood_type' => 'Shegun',
                        'polish_color' => 'Natural Lacquer',
                        'size_type' => 'Custom',
                        'custom_size' => '6 x 4 ft',
                        'custom_notes' => '7ft standard',
                    ],
                    [
                        'product_id' => $p2->id,
                        'quantity' => 2,
                        'unit_price' => '8500.00',
                        'wood_type' => 'Meheguni',
                        'polish_color' => 'Teak Gloss',
                        'size_type' => 'Regular',
                    ],
                ],
                'discount' => '2000.00',
                'delivery_charge' => '1000.00',
                'advance_paid' => '15000.00',
                'advance_payment_method' => PaymentMethod::Bkash->value,
                'advance_reference_note' => 'BK-998877',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->firstOrFail();
        $this->assertSame('INV-0001', $order->invoice_no);
        $this->assertSame('House 7, Road 2, Gulshan, Dhaka', $order->delivery_location);
        $this->assertSame(48, strlen($order->tracking_token));
        $this->assertSame('47000.00', $order->sub_total);
        $this->assertSame('46000.00', $order->grand_total);
        $this->assertSame('15000.00', $order->advance_paid);
        $this->assertSame('15000.00', $order->total_paid);
        $this->assertSame('31000.00', $order->due_amount);
        $this->assertSame(PaymentStatus::PartialPaid, $order->payment_status);
        $this->assertFalse($order->is_payment_verified);
        $this->assertSame(OrderStatus::PendingApproval, $order->internal_status);
        $this->assertCount(2, $order->items);
        $this->assertSame('Custom', $order->items[0]->size_type);
        $this->assertSame('6 x 4 ft', $order->items[0]->custom_size);
        $this->assertSame('Regular', $order->items[1]->size_type);
        $this->assertNull($order->items[1]->custom_size);

        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $order->id,
            'transaction_type' => TransactionType::Advance->value,
            'amount' => '15000.00',
            'payment_method' => PaymentMethod::Bkash->value,
        ]);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::ShowroomManager->value,
            'entity_type' => 'order',
            'entity_id' => $order->id,
        ]);

        $this->assertFalse(Gate::forUser($showroom)->allows('update', $order));
        $this->assertFalse(Gate::forUser($admin)->allows('update', $order));
        $this->assertTrue(Gate::forUser($sales)->allows('delete', $order));
        $this->assertFalse(Gate::forUser($showroom)->allows('delete', $order));
        $this->assertFalse(Gate::forUser($admin)->allows('delete', $order));
    }

    public function test_pre_approval_edit_syncs_advance_transaction_and_correction_loop_resets_verification(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        [$p1, , $customer] = $this->seedCatalogAndCustomer($sales);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'House 7, Road 2, Gulshan, Dhaka',
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);

        // Even if payment was somehow verified before correction, requesting correction must reset it.
        $order->update(['is_payment_verified' => true]);

        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('request_correction', [
                'message' => 'Please confirm delivery charge for Gulshan and adjust advance.',
            ])
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::CorrectionNeeded, $order->internal_status);
        $this->assertFalse($order->is_payment_verified);
        $this->assertDatabaseHas('order_revisions', [
            'order_id' => $order->id,
            'action_type' => RevisionActionType::Query->value,
        ]);

        // Sales edits order and changes advance amount & method -> payment_transactions row must update!
        Livewire::actingAs($sales)
            ->test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm([
                'delivery_charge' => '1000.00',
                'advance_paid' => '8000.00',
                'advance_payment_method' => PaymentMethod::Nagad->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame('31000.00', $order->grand_total);
        $this->assertSame('8000.00', $order->advance_paid);
        $this->assertSame('23000.00', $order->due_amount);

        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $order->id,
            'transaction_type' => TransactionType::Advance->value,
            'amount' => '8000.00',
            'payment_method' => PaymentMethod::Nagad->value,
        ]);
        $this->assertSame(1, $order->paymentTransactions()->count());

        // Sales resubmits -> status returns to Pending Approval, is_payment_verified remains false
        Livewire::actingAs($sales)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('resubmit_order', [
                'message' => 'Updated delivery charge to 1000 and advance to 8000 via Nagad.',
            ])
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::PendingApproval, $order->internal_status);
        $this->assertFalse($order->is_payment_verified);
        $this->assertDatabaseHas('order_revisions', [
            'order_id' => $order->id,
            'action_type' => RevisionActionType::Resubmit->value,
        ]);

        // Draft order slip PDF works for Sales
        $this->actingAs($sales)
            ->get(route('erp.orders.draft-slip', $order))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_sales_can_delete_pre_approval_order_but_not_after_approval(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        [$p1, , $customer] = $this->seedCatalogAndCustomer($sales);

        $workflow = app(OrderWorkflowService::class);

        $deletableOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'House 7, Road 2, Gulshan, Dhaka',
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);

        // Pre-approval order can be deleted by Sales via ViewOrder DeleteAction
        Livewire::actingAs($sales)
            ->test(ViewOrder::class, ['record' => $deletableOrder->getRouteKey()])
            ->callAction('delete')
            ->assertHasNoActionErrors();

        $this->assertSoftDeleted('orders', ['id' => $deletableOrder->id]);
        $this->assertDatabaseMissing('payment_transactions', ['order_id' => $deletableOrder->id]);
        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $deletableOrder->id,
            'to_status' => 'deleted_pre_approval',
        ]);
        $this->get('/track-order?t='.$deletableOrder->tracking_token)->assertNotFound();

        // Once approved by Showroom, Sales CANNOT edit or delete
        $approvedOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'House 7, Road 2, Gulshan, Dhaka',
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);

        $workflow->verifyPayment($showroom, $approvedOrder);
        $approvedOrder = $workflow->approveOrder($showroom, $approvedOrder);

        $this->assertFalse(Gate::forUser($sales)->allows('update', $approvedOrder));
        $this->assertFalse(Gate::forUser($sales)->allows('delete', $approvedOrder));

        $this->expectException(AuthorizationException::class);
        $workflow->deleteOrderBeforeApproval($sales, $approvedOrder);
    }

    public function test_single_order_view_renders_bangla_short_summary_for_sales_and_showroom(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Custom Bed',
            'category' => 'Bed',
            'standard_price' => '10800.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0099',
            'full_name' => 'নিখিল চন্দ্র',
            'primary_phone' => '01718829243',
            'created_by_id' => $sales->id,
        ]);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => '7 no ward Amtali pourosova, Amtali thana, Barguna dist',
            'discount' => '800.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '2000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => '10800.00',
                    'wood_type' => 'Meheguni',
                    'polish_color' => 'কাঠ কালার',
                    'size_type' => 'Regular',
                ],
            ],
        ]);

        foreach ([$sales, $showroom] as $viewer) {
            $this->actingAs($viewer)
                ->get("/erp/orders/{$order->id}")
                ->assertOk()
                ->assertSee('Short Summary')
                ->assertSee('নাম : নিখিল চন্দ্র')
                ->assertSee('ফোন : 01718829243')
                ->assertSee('ঠিকানা : 7 no ward Amtali pourosova, Amtali thana, Barguna dist')
                ->assertSee('মডেল : C-13')
                ->assertSee('কালার : কাঠ কালার')
                ->assertSee('সাইজ : ৬×৪ ফিট')
                ->assertSee('কাঠ : Meheguni')
                ->assertSee('পলিশ : হ্যান্ড পলিশ')
                ->assertSee('প্রাইস : 10,800 টাকা')
                ->assertSee('ডিসকাউন্ট : 800 টাকা')
                ->assertSee('ডিসকাউন্টের পর : 10,000 টাকা')
                ->assertSee('ডেলিভারি চার্জ : 1,000 টাকা')
                ->assertSee('টোটাল : 11,000 টাকা')
                ->assertSee('এডভান্স : 2,000 টাকা')
                ->assertSee('ডেলিভারির পর ডিউ : 9,000 টাকা');

            $this->flushSession();
        }

        // Custom size overrides Regular dimension in summary
        $customOrder = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'Dhaka',
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '0',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => '10800.00',
                    'wood_type' => 'Shegun',
                    'polish_color' => 'Natural',
                    'size_type' => 'Custom',
                    'custom_size' => '৭×৫ ফিট',
                ],
            ],
        ]);

        $this->assertStringContainsString('সাইজ : ৭×৫ ফিট', $customOrder->formatShortSummaryText());
    }

    public function test_item_color_sample_photos_attach_per_item_render_in_view_and_are_visible_to_factory(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('order-attachments/walnut-sample.jpg', 'fake-image-bytes');
        Storage::disk('local')->put('order-attachments/teak-sample.jpg', 'fake-image-bytes-2');

        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);
        [$p1, , $customer] = $this->seedCatalogAndCustomer($sales);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'Uttara, Dhaka',
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                [
                    'product_id' => $p1->id,
                    'quantity' => 1,
                    'unit_price' => '25000.00',
                    'wood_type' => 'Shegun',
                    'polish_color' => 'Dark Walnut',
                    'size_type' => 'Regular',
                    'color_photos' => ['order-attachments/walnut-sample.jpg'],
                ],
            ],
        ]);

        $item = $order->items()->firstOrFail();
        $attachment = $item->attachments()
            ->where('attachment_type', AttachmentType::ColorSamplePhoto->value)
            ->firstOrFail();

        $this->assertSame('order-attachments/walnut-sample.jpg', $attachment->file_url);

        // ViewOrder shows Color Sample under Visual Reference & private route link (never as main product thumb)
        $this->actingAs($sales)
            ->get("/erp/orders/{$order->id}")
            ->assertOk()
            ->assertSee('Color Sample')
            ->assertSee(route('erp.attachments.show', $attachment), false);

        $this->flushSession();

        // Pre-approval edit updates color_photos cleanly without orphaned duplicates
        $order = $workflow->updateOrderBeforeApproval($sales, $order, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'Uttara, Dhaka',
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                [
                    'product_id' => $p1->id,
                    'quantity' => 1,
                    'unit_price' => '25000.00',
                    'wood_type' => 'Shegun',
                    'polish_color' => 'Teak Gloss',
                    'size_type' => 'Regular',
                    'color_photos' => ['order-attachments/teak-sample.jpg'],
                ],
            ],
        ]);

        $this->assertSame(
            1,
            $order->attachments()->where('attachment_type', AttachmentType::ColorSamplePhoto->value)->count()
        );
        $updatedAttachment = $order->attachments()
            ->where('attachment_type', AttachmentType::ColorSamplePhoto->value)
            ->firstOrFail();
        $this->assertSame('order-attachments/teak-sample.jpg', $updatedAttachment->file_url);

        // Once approved for factory, Factory Manager can inspect the color sample photo
        $workflow->verifyPayment($showroom, $order);
        $workflow->approveOrder($showroom, $order);

        $this->actingAs($factory)
            ->get(route('erp.attachments.show', $updatedAttachment))
            ->assertOk();
    }
}
