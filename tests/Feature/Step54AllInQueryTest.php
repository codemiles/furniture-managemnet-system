<?php

namespace Tests\Feature;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\AllInQuery;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Services\AllInQueryService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class Step54AllInQueryTest extends TestCase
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

    public function test_all_in_query_access_blocks_factory_manager_and_hides_cash_balance_from_sales_manager(): void
    {
        $factory = $this->createStaff(UserRole::FactoryManager);
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $this->actingAs($factory)->get('/erp/all-in-query')->assertForbidden();
        $this->flushSession();

        $this->actingAs($sales)->get('/erp/all-in-query')->assertOk()->assertSee('All in Query');
        $this->flushSession();

        $this->actingAs($showroom)->get('/erp/all-in-query')->assertOk()->assertSee('All in Query');
        $this->flushSession();

        $this->actingAs($admin)->get('/erp/all-in-query')->assertOk()->assertSee('All in Query');

        $service = app(AllInQueryService::class);
        $this->assertSame([], $service->allowedModesForUser($factory));

        $salesModes = array_keys($service->allowedModesForUser($sales));
        $this->assertSame(['product', 'customer', 'delivery'], $salesModes);
        $this->assertNotContains('cash', $salesModes);
        $this->assertNotContains('expense', $salesModes);

        $showroomModes = array_keys($service->allowedModesForUser($showroom));
        $this->assertSame(['product', 'cash', 'customer', 'delivery', 'expense'], $showroomModes);

        // Tampering query_type or switchMode to 'cash' / 'expense' as SalesManager is normalized back to 'product'
        Livewire::actingAs($sales)
            ->test(AllInQuery::class)
            ->set('data.query_type', 'cash')
            ->assertDontSee('Total Verified Collection')
            ->call('switchMode', 'expense')
            ->assertDontSee('Net Cash Flow');

        Livewire::actingAs($admin)
            ->test(AllInQuery::class)
            ->call('switchMode', 'cash')
            ->assertSee('Total Verified Collection')
            ->call('setPreset', 'today')
            ->assertSet('data.preset', 'today');
    }

    public function test_product_query_and_admin_cash_customer_delivery_expense_queries_are_exact(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $sofa = ProductCatalog::query()->create([
            'model_code' => 'SOFA-777',
            'model_name' => 'Royal Chesterfield Sofa',
            'category' => 'Sofa',
            'standard_price' => '30000.00',
            'is_active' => true,
        ]);

        $bed = ProductCatalog::query()->create([
            'model_code' => 'BED-888',
            'model_name' => 'Teak King Bed',
            'category' => 'Bed',
            'standard_price' => '70000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $sofa->id,
            'available_qty' => 10,
            'display_qty' => 2,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9001',
            'full_name' => 'Arif Hossain',
            'primary_phone' => '01711223344',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        // Order 1: Showroom Stock, 2x SOFA-777 (= 60,000), Delivered (all 60,000 paid)
        $order1 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '20000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $sofa->id, 'quantity' => 2, 'unit_price' => '30000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order1);
        $order1 = $workflow->approveOrder($showroom, $order1);
        $order1 = $workflow->markDelivered($showroom, $order1, [
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'driver_name' => 'Karim',
            'due_payment_method' => PaymentMethod::Cash->value,
            'full_due_confirmed' => true,
        ]);

        // Order 2: Factory Multi-model (1x SOFA-777 = 30,000 + 1x BED-888 = 70,000), Verified Advance 40,000 -> In Production
        // SOFA-777 proportional share = 30% of 40,000 = 12,000.00 collected; due share = 30% of 60,000 = 18,000.00
        $order2 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '40000.00',
            'advance_payment_method' => PaymentMethod::Bank->value,
            'items' => [
                ['product_id' => $sofa->id, 'quantity' => 1, 'unit_price' => '30000.00'],
                ['product_id' => $bed->id, 'quantity' => 1, 'unit_price' => '70000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order2);
        $order2 = $workflow->approveOrder($showroom, $order2);
        $order2 = $workflow->confirmProduction($factory, $order2, 'Rahim Karigor');

        // Order 3: 1x SOFA-777, Cancelled (excluded from totals, counted in cancelled)
        $order3 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(9)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '0',
            'items' => [
                ['product_id' => $sofa->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);
        $workflow->cancelOrder($showroom, $order3, 'Customer changed mind', false);

        ShowroomExpense::query()->create([
            'showroom_manager_id' => $showroom->id,
            'expense_date' => now()->toDateString(),
            'expense_head' => 'Tea & Snacks',
            'amount' => '1500.00',
            'notes' => 'Guest hospitality',
        ]);

        $service = app(AllInQueryService::class);

        // Product query isolated strictly to SOFA-777
        $sofaResult = $service->queryProductSummary($admin, $sofa->id, null, 'this_month');
        $this->assertSame(2, $sofaResult['summary']['total_orders']);
        $this->assertSame(3, $sofaResult['summary']['total_qty']);
        $this->assertSame(2, $sofaResult['summary']['delivered_qty']);
        $this->assertSame(1, $sofaResult['summary']['in_production_qty']);
        $this->assertSame(1, $sofaResult['summary']['cancelled_qty']);
        $this->assertSame('90000.00', $sofaResult['summary']['model_sales_value']);
        $this->assertSame('72000.00', $sofaResult['summary']['model_collected']);
        $this->assertSame('18000.00', $sofaResult['summary']['model_due']);

        // Cash query for SuperAdmin
        $cashResult = $service->queryCashCollection($admin, null, null, 'this_month');
        $this->assertSame('100000.00', $cashResult['summary']['total_collected']);
        $this->assertSame('40000.00', $cashResult['summary']['channels']['cash']);
        $this->assertSame('20000.00', $cashResult['summary']['channels']['bkash']);
        $this->assertSame('40000.00', $cashResult['summary']['channels']['bank']);

        // Customer query
        $customerResult = $service->queryCustomerSummary($sales, $customer->id, 'all_time');
        $this->assertSame(2, $customerResult['summary']['total_orders']);
        $this->assertSame(1, $customerResult['summary']['cancelled_orders']);
        $this->assertSame('160000.00', $customerResult['summary']['total_billed']);
        $this->assertSame('100000.00', $customerResult['summary']['total_paid']);
        $this->assertSame('60000.00', $customerResult['summary']['total_due']);

        // Delivery query
        $deliveryResult = $service->queryDeliverySchedule($showroom, null, null, 'all_time');
        $this->assertSame(3, $deliveryResult['summary']['matching_orders']);
        $this->assertSame('60000.00', $deliveryResult['summary']['pending_due_on_delivery']);

        // Expense & Net Cash query
        $expenseResult = $service->queryExpenseSummary($admin, 'this_month');
        $this->assertSame('100000.00', $expenseResult['summary']['total_collected']);
        $this->assertSame('1500.00', $expenseResult['summary']['total_expenses']);
        $this->assertSame('98500.00', $expenseResult['summary']['net_cash']);

        // Livewire UI renders SOFA-777 counts & collected cash accurately in Bangladeshi format (English-only labels)
        Livewire::actingAs($admin)
            ->test(AllInQuery::class)
            ->set('data.query_type', 'product')
            ->set('data.product_id', $sofa->id)
            ->set('data.preset', 'this_month')
            ->assertSee('SOFA-777')
            ->assertSee('3 pcs')
            ->assertSee('৳ 72,000')
            ->assertSee('Pending')
            ->assertSee('Cancelled')
            ->assertDontSee('উঠেছে')
            ->assertDontSee('বকেয়া')
            ->assertDontSee('মোট')
            ->call('removeFilter', 'product_id')
            ->assertSet('data.product_id', null)
            ->call('switchMode', 'delivery')
            ->assertSee('Delivery Schedule')
            ->assertSee('Matching Orders')
            ->call('switchMode', 'expense')
            ->assertSee('Net Cash Flow')
            ->assertSee('Recorded Expenses')
            ->call('switchMode', 'customer')
            ->set('data.customer_id', $customer->id)
            ->assertSee('Arif Hossain')
            ->assertSee('Verified Paid')
            ->set('data.preset', 'custom')
            ->call('applyCustomRange', '2020-01-01', '2020-01-02')
            ->assertSee('No results for these filters');
    }

    public function test_sales_manager_all_in_query_is_strictly_scoped_to_own_orders_and_shows_personal_notice(): void
    {
        Storage::fake('local');
        $salesA = $this->createStaff(UserRole::SalesManager);
        $salesA->update(['name' => 'Shakil Sales']);

        $salesB = $this->createStaff(UserRole::SalesManager);
        $salesB->update(['name' => 'Nadia Sales']);

        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'CHAIR-501',
            'model_name' => 'Executive Teak Chair',
            'category' => 'Chair',
            'standard_price' => '15000.00',
            'is_active' => true,
        ]);

        $customerA = Customer::query()->create([
            'customer_code' => 'CUST-A001',
            'full_name' => 'Customer Of Shakil',
            'primary_phone' => '01710000001',
            'created_by_id' => $salesA->id,
        ]);

        $customerB = Customer::query()->create([
            'customer_code' => 'CUST-B002',
            'full_name' => 'Customer Of Nadia',
            'primary_phone' => '01720000002',
            'created_by_id' => $salesB->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        $orderA = $workflow->createOrder($salesA, [
            'customer_id' => $customerA->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '15000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $orderA);
        $orderA = $workflow->approveOrder($showroom, $orderA);

        $orderB = $workflow->createOrder($salesB, [
            'customer_id' => $customerB->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '10000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '15000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $orderB);
        $orderB = $workflow->approveOrder($showroom, $orderB);

        $service = app(AllInQueryService::class);

        // Product mode: Sales A sees ONLY own 1 order (15,000), never Sales B's 2 qty (30,000)
        $prodA = $service->queryProductSummary($salesA, $product->id, null, 'this_month');
        $this->assertSame(1, $prodA['summary']['total_orders']);
        $this->assertSame(1, $prodA['summary']['total_qty']);
        $this->assertSame('15000.00', $prodA['summary']['model_sales_value']);
        $this->assertSame([$orderA->invoice_no], array_column($prodA['rows'], 'invoice_no'));

        // Delivery mode: Sales A sees ONLY own order
        $delivA = $service->queryDeliverySchedule($salesA, null, null, 'all_time');
        $this->assertSame(1, $delivA['summary']['matching_orders']);
        $this->assertSame([$orderA->invoice_no], array_column($delivA['rows'], 'invoice_no'));

        // Customer mode: tampering customer_id to Sales B's customer returns null customer and 0 orders
        $tamperedCust = $service->queryCustomerSummary($salesA, $customerB->id, 'all_time');
        $this->assertNull($tamperedCust['customer']);
        $this->assertSame(0, $tamperedCust['summary']['total_orders']);

        // Showroom Manager still sees ALL orders (both A and B)
        $prodShowroom = $service->queryProductSummary($showroom, $product->id, null, 'this_month');
        $this->assertSame(2, $prodShowroom['summary']['total_orders']);
        $this->assertSame(3, $prodShowroom['summary']['total_qty']);

        // UI shows personal notice with Sales Manager's name, hides other Sales Manager's order & customer
        Livewire::actingAs($salesA)
            ->test(AllInQuery::class)
            ->assertSee('This data query is only for you')
            ->assertSee('Shakil Sales')
            ->assertSee($orderA->invoice_no)
            ->assertDontSee($orderB->invoice_no)
            ->assertDontSee('Customer Of Nadia');

        // Showroom Manager does NOT see the personal-scope notice
        Livewire::actingAs($showroom)
            ->test(AllInQuery::class)
            ->assertDontSee('This data query is only for you')
            ->assertSee($orderA->invoice_no)
            ->assertSee($orderB->invoice_no);
    }
}
