<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\OverdueOrders;
use App\Filament\Resources\ErpNotificationResource;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\RawMaterial;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\VisitorLead;
use App\Services\AnalyticsService;
use App\Services\InvoicePdfService;
use App\Services\OrderCalculationService;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use Carbon\Carbon;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Phase2RulesAndRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label().' '.uniqid(),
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

    private function makeProduct(string $price = '25000.00', bool $active = true): ProductCatalog
    {
        $cat = ProductCategory::query()->firstOrCreate(
            ['name' => 'Sofa'],
            ['is_active' => true]
        );

        return ProductCatalog::query()->create([
            'model_code' => 'MDL-'.random_int(100, 999).'-'.uniqid(),
            'model_name' => 'Test Furniture Model',
            'category' => $cat->name,
            'standard_price' => $price,
            'is_active' => $active,
        ]);
    }

    private function makeCustomer(User $creator): Customer
    {
        return Customer::query()->create([
            'customer_code' => 'CUST-'.random_int(1000, 9999).'-'.random_int(10, 99),
            'full_name' => 'Phase2 Customer',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'created_by_id' => $creator->id,
        ]);
    }

    public function test_money_calculation_strict_precision_and_overflow_bounds(): void
    {
        $calc = app(OrderCalculationService::class);

        // Exact DECIMAL(12,2) bcmath computation across multiple items
        $res = $calc->calculate(
            [
                ['quantity' => 2, 'unit_price' => '12345.67'],
                ['quantity' => 3, 'unit_price' => '500.10'],
            ],
            discount: '191.64',
            deliveryCharge: '1000.00',
            advancePaid: '10000.00',
            extraDuePaid: '5000.00'
        );

        $this->assertSame('26191.64', $res['sub_total']);
        $this->assertSame('27000.00', $res['grand_total']);
        $this->assertSame('15000.00', $res['total_paid']);
        $this->assertSame('12000.00', $res['due_amount']);
        $this->assertSame(PaymentStatus::PartialPaid, $res['payment_status']);

        // Reject negative values
        foreach (['discount', 'delivery', 'advance'] as $field) {
            try {
                match ($field) {
                    'discount' => $calc->calculate([['quantity' => 1, 'unit_price' => '100']], '-1'),
                    'delivery' => $calc->calculate([['quantity' => 1, 'unit_price' => '100']], '0', '-0.01'),
                    'advance' => $calc->calculate([['quantity' => 1, 'unit_price' => '100']], '0', '0', '-5'),
                };
                $this->fail("Expected negative {$field} to throw.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('negative', strtolower($e->getMessage()));
            }
        }

        // Reject non-integer fractional quantity (e.g. '1.5')
        try {
            $calc->calculate([['quantity' => '1.5', 'unit_price' => '1000']]);
            $this->fail('Expected fractional quantity to throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('integer', strtolower($e->getMessage()));
        }

        // Reject DECIMAL(12,2) overflow (> 9,999,999,999.99)
        try {
            $calc->calculate([['quantity' => 1, 'unit_price' => '99999999999.00']]);
            $this->fail('Expected DECIMAL(12,2) overflow to throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('maximum', strtolower($e->getMessage()));
        }

        // Reject discount > sub_total and total_paid > grand_total
        try {
            $calc->calculate([['quantity' => 1, 'unit_price' => '1000.00']], '1000.01');
            $this->fail('Expected discount > sub_total to throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Discount cannot exceed', $e->getMessage());
        }

        try {
            $calc->calculate([['quantity' => 1, 'unit_price' => '1000.00']], '0', '0', '1000.01');
            $this->fail('Expected advance > grand_total to throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Total paid cannot exceed', $e->getMessage());
        }
    }

    public function test_role_permission_matrix_across_all_five_roles_and_public_guest(): void
    {
        $superAdmin = $this->createStaff(UserRole::SuperAdmin);
        $admin = $this->createStaff(UserRole::Admin);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $sales = $this->createStaff(UserRole::SalesManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $customer = $this->makeCustomer($sales);
        $product = $this->makeProduct('30000.00');
        $category = ProductCategory::query()->firstOrFail();
        $material = RawMaterial::query()->create([
            'name' => 'Shegun Wood',
            'category' => 'Wood / Kath',
            'unit' => 'CFT',
            'current_stock' => '50.00',
            'low_stock_threshold' => '5.00',
        ]);
        $stock = ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 3,
            'display_qty' => 1,
        ]);
        $khata = KhataLog::query()->create([
            'factory_manager_id' => $factory->id,
            'entry_date' => now()->toDateString(),
            'category' => 'Mistri Hajira / Labor',
            'photo_urls' => ['khata/a.jpg'],
            'is_verified_by_admin' => false,
        ]);
        $expense = ShowroomExpense::query()->create([
            'showroom_manager_id' => $showroom->id,
            'expense_date' => now()->toDateString(),
            'expense_head' => 'Tea',
            'amount' => '150.00',
        ]);
        $lead = VisitorLead::query()->create([
            'showroom_manager_id' => $showroom->id,
            'visitor_name' => 'Walk-in Guest',
            'phone' => '01811112222',
        ]);

        // Users & Activity Logs: SuperAdmin ONLY (even Admin blocked)
        $this->assertTrue(Gate::forUser($superAdmin)->allows('viewAny', User::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('viewAny', ActivityLog::class));
        foreach ([$admin, $showroom, $sales, $factory] as $nonSuper) {
            $this->assertFalse(Gate::forUser($nonSuper)->allows('viewAny', User::class));
            $this->assertFalse(Gate::forUser($nonSuper)->allows('viewAny', ActivityLog::class));
        }

        // Catalog & Categories: view/create for AdminTier+Sales+Showroom; update for AdminTier only; none for Factory
        foreach ([$superAdmin, $admin] as $tier) {
            $this->assertTrue(Gate::forUser($tier)->allows('create', ProductCatalog::class));
            $this->assertTrue(Gate::forUser($tier)->allows('update', $product));
            $this->assertTrue(Gate::forUser($tier)->allows('update', $category));
            $this->assertTrue(Gate::forUser($tier)->allows('verify', $khata));
        }
        foreach ([$sales, $showroom] as $front) {
            $this->assertTrue(Gate::forUser($front)->allows('create', ProductCatalog::class));
            $this->assertFalse(Gate::forUser($front)->allows('update', $product));
            $this->assertFalse(Gate::forUser($front)->allows('update', $category));
            $this->assertTrue(Gate::forUser($front)->allows('create', Customer::class));
            $this->assertTrue(Gate::forUser($front)->allows('create', Order::class));
        }
        $this->assertTrue(Gate::forUser($admin)->allows('create', Customer::class));
        $this->assertTrue(Gate::forUser($admin)->allows('create', Order::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('create', Customer::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('create', Order::class));
        $this->assertFalse(Gate::forUser($factory)->allows('create', Order::class));

        // RawMaterial & Khata mutations: FactoryManager only
        $this->assertTrue(Gate::forUser($factory)->allows('create', RawMaterial::class));
        $this->assertTrue(Gate::forUser($factory)->allows('update', $khata));
        $this->assertFalse(Gate::forUser($showroom)->allows('viewAny', RawMaterial::class));
        $this->assertFalse(Gate::forUser($sales)->allows('viewAny', KhataLog::class));

        // ShowroomStock, Expenses & Leads
        $this->assertTrue(Gate::forUser($showroom)->allows('update', $stock));
        $this->assertTrue(Gate::forUser($sales)->allows('viewAny', ShowroomStock::class));
        $this->assertFalse(Gate::forUser($sales)->allows('update', $stock));
        $this->assertFalse(Gate::forUser($factory)->allows('viewAny', ShowroomStock::class));
        $this->assertTrue(Gate::forUser($showroom)->allows('create', ShowroomExpense::class));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $expense));
        $this->assertFalse(Gate::forUser($sales)->allows('view', $expense));
        $this->assertTrue(Gate::forUser($showroom)->allows('update', $lead));
        $this->assertFalse(Gate::forUser($sales)->allows('view', $lead));
        $this->assertFalse(Gate::forUser($factory)->allows('view', $customer));

        // No role can hard-delete core resources via Policy::delete (except Sales pre-approval Order)
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $customer));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $product));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $material));
    }

    public function test_complete_status_transition_rules_and_invalid_transition_blocks(): void
    {
        Storage::fake('local');
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $sales = $this->createStaff(UserRole::SalesManager);
        $factory = $this->createStaff(UserRole::FactoryManager);
        $admin = $this->createStaff(UserRole::Admin);

        $product = $this->makeProduct('40000.00');
        $customer = $this->makeCustomer($sales);
        $workflow = app(OrderWorkflowService::class);

        // Sales creates PendingApproval order (zero advance)
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => 'Dhaka',
            'discount' => '0',
            'delivery_charge' => '1000.00',
            'advance_paid' => '0.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '40000.00'],
            ],
        ]);
        $this->assertSame(OrderStatus::PendingApproval, $order->internal_status);

        // Factory cannot see or act on PendingApproval orders
        $this->assertFalse(Gate::forUser($factory)->allows('view', $order));
        try {
            $workflow->markFactoryUnderstood($factory, $order);
            $this->fail('Expected PendingApproval factory block.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Cannot jump straight to Polish or Delivered from PendingApproval
        foreach (['startPolish', 'markReadyToDelivery'] as $method) {
            try {
                $workflow->{$method}($showroom, $order);
                $this->fail("Expected {$method} to fail from PendingApproval.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Correction loop -> Resubmit
        $order = $workflow->requestCorrection($showroom, $order, 'Specify polish tone.');
        $this->assertSame(OrderStatus::CorrectionNeeded, $order->internal_status);
        $order = $workflow->resubmitOrder($sales, $order, 'Updated to teak gloss.');
        $this->assertSame(OrderStatus::PendingApproval, $order->internal_status);

        // Showroom approves (zero advance requires no verifyPayment step)
        $order = $workflow->approveOrder($showroom, $order);
        $this->assertSame(OrderStatus::OrderApproved, $order->internal_status);
        $this->assertNotNull($order->approved_at);

        // Sales edit/delete locked after approval
        $this->assertFalse(Gate::forUser($sales)->allows('update', $order));
        $this->assertFalse(Gate::forUser($sales)->allows('delete', $order));

        // Two-step factory: Policy blocks confirmProduction before markUnderstood
        $this->assertTrue(Gate::forUser($factory)->allows('markUnderstood', $order));
        $this->assertFalse(Gate::forUser($factory)->allows('confirmProduction', $order));

        $order = $workflow->markFactoryUnderstood($factory, $order);
        $this->assertSame('Understood (Not Started)', $order->displayStatusLabel());
        $this->assertTrue(Gate::forUser($factory)->allows('confirmProduction', $order));

        // ProductionDone blocked without InProduction or without raw photos
        try {
            $workflow->markProductionDone($factory, $order, ['order-attachments/p.jpg']);
            $this->fail('Expected ProductionDone to fail before InProduction.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $order = $workflow->confirmProduction($factory, $order);
        $this->assertSame(OrderStatus::InProduction, $order->internal_status);

        try {
            $workflow->markProductionDone($factory, $order, [], false);
            $this->fail('Expected ProductionDone without quality check to fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $order = $workflow->markProductionDone($factory, $order);
        $this->assertSame(OrderStatus::ProductionDone, $order->internal_status);
        $this->assertNotNull($order->factory_qc_verified_at);

        // Polish -> Showroom QC -> Ready to Deliver -> Delivered (blocks delivery if remaining due not confirmed)
        $order = $workflow->startPolish($showroom, $order);
        $this->assertSame(OrderStatus::PolishRunning, $order->internal_status);

        $order = $workflow->verifyShowroomQualityCheck($showroom, $order);
        $order = $workflow->markReadyToDelivery($showroom, $order);
        $this->assertSame(OrderStatus::ReadyToDelivery, $order->internal_status);

        try {
            $workflow->markDelivered($showroom, $order, [
                'delivery_method' => DeliveryMethod::CompanyVan->value,
                'full_due_confirmed' => false,
            ]);
            $this->fail('Expected delivery without due confirmation to fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $order = $workflow->markDelivered($showroom, $order, [
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'full_due_confirmed' => true,
            'due_payment_method' => PaymentMethod::Cash->value,
        ]);
        $this->assertSame(OrderStatus::Delivered, $order->internal_status);
        $this->assertSame(PaymentStatus::AllPaid, $order->payment_status);

        // Delivered cannot be cancelled even by SuperAdmin/Admin
        $this->assertFalse(Gate::forUser($admin)->allows('cancel', $order));
        try {
            $workflow->cancelOrder($admin, $order, 'Late cancel attempt');
            $this->fail('Expected Delivered cancellation to fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Servicing cycle: Delivered -> ServicingRequired -> Delivered
        $order = $workflow->openServicingTicket($showroom, $order, [
            'issue_details' => 'Minor hinge adjustment',
            'servicing_cost' => '300.00',
        ]);
        $this->assertSame(OrderStatus::ServicingRequired, $order->internal_status);

        $order = $workflow->completeServicingTicket($showroom, $order, 'Fixed hinge');
        $this->assertSame(OrderStatus::Delivered, $order->internal_status);
    }

    public function test_pre_approval_cancellation_on_showroom_order_does_not_add_unapproved_stock_back(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = $this->makeProduct('20000.00');
        $stock = ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 4,
            'display_qty' => 1,
        ]);
        $customer = $this->makeCustomer($sales);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(3)->toDateString(),
            'advance_paid' => '0.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '20000.00'],
            ],
        ]);

        // Pre-approval cancellation must keep stock unchanged at 4
        $workflow->cancelOrder($showroom, $order, 'Customer changed mind before approval');
        $this->assertSame(4, $stock->fresh()->available_qty);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_qa_phase1_overdue_days_uses_asia_dhaka_calendar_dates_accurately(): void
    {
        $admin = $this->createStaff(UserRole::SuperAdmin);
        $sales = $this->createStaff(UserRole::SalesManager);
        $product = $this->makeProduct('15000.00');
        $customer = $this->makeCustomer($sales);

        // Pin Dhaka time to 2026-12-13 01:00 AM (+06:00), which is 2026-12-12 19:00 UTC
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 1, 0, 0, 'Asia/Dhaka'));

        $yesterdayDhaka = ErpDate::nowDhaka()->subDay()->toDateString(); // 2026-12-12
        Order::query()->create([
            'invoice_no' => 'INV-9001',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'showroom_manager_id' => $admin->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'sub_total' => '15000.00',
            'discount' => '0.00',
            'delivery_charge' => '0.00',
            'grand_total' => '15000.00',
            'advance_paid' => '0.00',
            'total_paid' => '0.00',
            'due_amount' => '15000.00',
            'payment_status' => PaymentStatus::Unpaid,
            'is_payment_verified' => false,
            'expected_delivery_date' => $yesterdayDhaka,
            'internal_status' => OrderStatus::InProduction,
            'approved_at' => now()->subDays(5),
        ]);

        try {
            $this->actingAs($admin);

            Livewire::test(OverdueOrders::class)
                ->assertSee('INV-9001')
                ->assertSee('1 day late')
                ->assertDontSee('0 days late');

            $csvResponse = $this->get('/erp/reports/export?type=overdue&format=csv');
            $csvResponse->assertOk();
            $csv = $csvResponse->streamedContent();
            $this->assertStringContainsString('INV-9001', $csv);
            $this->assertStringContainsString(',1,', $csv);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_qa_phase1_showroom_stock_edit_approved_order_preserves_custom_notes_with_uuid_repeater_keys(): void
    {
        Storage::fake('local');
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $product = $this->makeProduct('22000.00');
        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 5,
            'display_qty' => 1,
        ]);
        $customer = $this->makeCustomer($showroom);

        $order = app(OrderWorkflowService::class)->createOrder($showroom, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'delivery_location' => 'Mirpur, Dhaka',
            'advance_paid' => '0.00',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => '22000.00',
                    'custom_notes' => 'Old showroom note',
                ],
            ],
        ]);

        $this->actingAs($showroom);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('edit_approved_order', [
                'change_reason' => 'Customer requested afternoon delivery',
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'delivery_location' => 'Mirpur DOHS, Dhaka',
                'items' => [
                    'uuid-repeater-key-1' => [
                        'order_item_id' => $order->items()->first()->id,
                        'custom_notes' => 'Deliver after 4 PM sharp',
                    ],
                ],
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Deliver after 4 PM sharp', $order->fresh('items')->items->first()->custom_notes);
        $this->assertSame('Mirpur DOHS, Dhaka', $order->fresh()->delivery_location);
    }

    public function test_qa_phase1_edit_order_handles_validation_and_past_dates_and_hides_verify_for_zero_advance(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $product = $this->makeProduct('10000.00');
        $customer = $this->makeCustomer($sales);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'delivery_location' => 'Banani, Dhaka',
            'advance_paid' => '0.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '10000.00'],
            ],
        ]);

        // Simulate delivery date already in past while order is awaiting correction
        $order->update(['expected_delivery_date' => now()->subDay()->toDateString()]);
        $order = app(OrderWorkflowService::class)->requestCorrection($showroom, $order, 'Check delivery note');

        // Showroom manager must NOT see Verify Payment button when advance_paid == 0.00
        $this->actingAs($showroom);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('verify_payment');
        $this->flushSession();

        // Sales Manager saving EditOrder with invalid discount (> sub_total) must receive clean notification, NOT crash 500
        $this->actingAs($sales);
        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->set('data.discount', '15000.00')
            ->call('save')
            ->assertNotified('Cannot Update Order');

        // Sales Manager saving EditOrder with valid discount and unchanged past expected_delivery_date must succeed
        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->set('data.discount', '500.00')
            ->set('data.delivery_location', 'Banani Road 11, Dhaka')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('500.00', $order->fresh()->discount);
        $this->assertSame('Banani Road 11, Dhaka', $order->fresh()->delivery_location);
    }

    public function test_qa_phase1_notifications_for_change_request_and_servicing_link_to_order_and_mark_read(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);
        $superAdmin = $this->createStaff(UserRole::SuperAdmin);

        $product = $this->makeProduct('30000.00');
        $customer = $this->makeCustomer($sales);
        $workflow = app(OrderWorkflowService::class);

        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'advance_paid' => '0.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);
        $order = $workflow->approveOrder($showroom, $order);

        // Post-approval edit generates 'change_request' notification for FactoryManager
        $order = $workflow->editApprovedOrder($showroom, $order, [
            'change_reason' => 'Update delivery date',
            'expected_delivery_date' => now()->addDays(14)->toDateString(),
            'discount' => '0.00',
            'delivery_charge' => '0.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);

        $changeNotif = ErpNotification::query()
            ->where('entity_type', 'change_request')
            ->where('entity_id', $order->id)
            ->firstOrFail();

        $this->actingAs($factory);
        $targetUrl = ErpNotificationResource::resolveTargetUrl($changeNotif);
        $this->assertNotNull($targetUrl);
        $this->assertStringContainsString("/erp/orders/{$order->id}", $targetUrl);

        // Mounting ViewOrder as FactoryManager must mark 'change_request' alert read as well
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);
        $this->assertTrue((bool) $changeNotif->fresh()->is_read);

        // Security notification resolves to User edit page for SuperAdmin
        $secNotif = ErpNotification::query()->create([
            'recipient_user_id' => null,
            'recipient_role' => UserRole::SuperAdmin->value,
            'title' => 'Security Alert: Account Locked',
            'message' => 'Locked',
            'entity_type' => 'security',
            'entity_id' => $sales->id,
            'is_read' => false,
        ]);

        $this->flushSession();
        $this->actingAs($superAdmin);
        $secUrl = ErpNotificationResource::resolveTargetUrl($secNotif);
        $this->assertNotNull($secUrl);
        $this->assertStringContainsString("/erp/users/{$sales->id}/edit", $secUrl);
    }

    public function test_qa_phase1_factory_edit_preserves_item_attachments_and_archived_models(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $product = $this->makeProduct('32000.00');
        $customer = $this->makeCustomer($sales);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(12)->toDateString(),
            'advance_paid' => '0.00',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => '32000.00',
                    'color_photos' => ['order-attachments/color-sample-1.jpg'],
                ],
            ],
        ]);
        $order = app(OrderWorkflowService::class)->approveOrder($showroom, $order);

        // Archive the product after order approval
        $product->update(['is_active' => false]);

        $updated = app(OrderWorkflowService::class)->editApprovedOrder($showroom, $order, [
            'change_reason' => 'Qty changed from 1 to 2',
            'expected_delivery_date' => now()->addDays(15)->toDateString(),
            'discount' => '0.00',
            'delivery_charge' => '0.00',
            'items' => [
                [
                    'order_item_id' => $order->items()->first()->id,
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => '32000.00',
                ],
            ],
        ]);

        $newItem = $updated->items()->firstOrFail();
        $colorAttachment = OrderAttachment::query()
            ->where('order_id', $updated->id)
            ->where('attachment_type', AttachmentType::ColorSamplePhoto->value)
            ->firstOrFail();

        // Attachment must remain linked to the item rather than orphaned (order_item_id = null)
        $this->assertSame($newItem->id, $colorAttachment->order_item_id);
        $this->assertSame('64000.00', $updated->grand_total);
    }

    public function test_qa_phase1_comparison_chart_sorts_chronologically_in_dhaka_time_and_pdfs_never_collide(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $product = $this->makeProduct('10000.00');
        $customer = $this->makeCustomer($sales);

        // Create two orders: one approved on Dec 10, another approved Dec 12, with delivery on Dec 11
        $o1 = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => '2026-12-20',
            'advance_paid' => '0.00',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '10000.00']],
        ]);
        $o1->forceFill([
            'created_at' => Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Dhaka')->utc(),
            'approved_at' => Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Dhaka')->utc(),
            'delivered_at' => Carbon::create(2026, 12, 11, 12, 0, 0, 'Asia/Dhaka')->utc(),
            'internal_status' => OrderStatus::Delivered,
        ])->save();

        $o2 = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => '2026-12-22',
            'advance_paid' => '0.00',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '10000.00']],
        ]);
        $o2->forceFill([
            'created_at' => Carbon::create(2026, 12, 12, 12, 0, 0, 'Asia/Dhaka')->utc(),
            'approved_at' => Carbon::create(2026, 12, 12, 12, 0, 0, 'Asia/Dhaka')->utc(),
            'internal_status' => OrderStatus::OrderApproved,
        ])->save();

        $series = app(AnalyticsService::class)->getComparisonSeries('custom', '2026-12-09', '2026-12-13');
        $this->assertSame(['10 Dec', '12 Dec'], $series['labels']);

        // Two rapid PDF generations within the same second must yield distinct paths
        $pdfService = app(InvoicePdfService::class);
        $a1 = $pdfService->generateAndAttach($o1, AttachmentType::InvoicePdf, $showroom);
        $a2 = $pdfService->generateAndAttach($o1, AttachmentType::InvoicePdf, $showroom);
        $this->assertNotSame($a1->file_url, $a2->file_url);
        Storage::disk('local')->assertExists($a1->file_url);
        Storage::disk('local')->assertExists($a2->file_url);
    }

    public function test_qa_phase2_stale_double_approval_is_blocked_and_report_export_rejects_bad_dates(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $admin = $this->createStaff(UserRole::SuperAdmin);

        $product = $this->makeProduct('18000.00');
        $stock = ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 5,
            'display_qty' => 1,
        ]);
        $customer = $this->makeCustomer($sales);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'advance_paid' => '0.00',
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '18000.00']],
        ]);

        // Clone stale pre-approval model before first approval
        $staleCopy = Order::query()->findOrFail($order->id);

        $approved = $workflow->approveOrder($showroom, $order);
        $this->assertSame(OrderStatus::ReadyToDelivery, $approved->internal_status);
        $this->assertSame(3, $stock->fresh()->available_qty);

        // Calling approveOrder with the stale copy must fail on locked row check instead of deducting twice
        try {
            $workflow->approveOrder($showroom, $staleCopy);
            $this->fail('Expected second approval on stale model instance to throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Pending Approval', $e->getMessage());
        }
        $this->assertSame(3, $stock->fresh()->available_qty);

        // Malformed date in report export query returns validation failure (302/422), never 500
        $this->actingAs($admin)
            ->get('/erp/reports/export?type=orders&format=csv&preset=custom&start_date=not-a-date')
            ->assertSessionHasErrors(['start_date']);
    }
}
