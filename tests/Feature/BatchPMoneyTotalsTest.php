<?php

namespace Tests\Feature;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Services\AllInQueryService;
use App\Services\AnalyticsService;
use App\Services\OrderTotalsService;
use App\Services\OrderWorkflowService;
use App\Services\ReportExportService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BatchPMoneyTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role, string $name): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $name,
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

    public function test_dashboard_all_in_query_reports_customer_and_audit_command_reconcile_across_all_scenarios(): void
    {
        Storage::fake('local');
        $admin = $this->createStaff(UserRole::SuperAdmin, 'Super Admin P');
        $showroom = $this->createStaff(UserRole::ShowroomManager, 'Showroom P');
        $salesA = $this->createStaff(UserRole::SalesManager, 'Sales A');
        $salesB = $this->createStaff(UserRole::SalesManager, 'Sales B');

        $bed = ProductCatalog::query()->create([
            'model_code' => 'BED-P1',
            'model_name' => 'Royal Bed P1',
            'category' => 'Bed',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);

        $table = ProductCatalog::query()->create([
            'model_code' => 'TBL-P2',
            'model_name' => 'Side Table P2',
            'category' => 'Table',
            'standard_price' => '5000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create(['product_id' => $bed->id, 'available_qty' => 20, 'display_qty' => 2]);
        ShowroomStock::query()->create(['product_id' => $table->id, 'available_qty' => 20, 'display_qty' => 2]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9901',
            'full_name' => 'Sensitive Privacy Name',
            'primary_phone' => '01799887766',
            'street_address' => 'Road 9',
            'area_thana' => 'Mirpur',
            'district' => 'Dhaka',
            'created_by_id' => $salesA->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        // Order 1 (Sales A): multi-item (25,000 + 2x5,000 = 35,000) - discount 2,000 + mattress 3,000 + delivery 1,500 = 37,500
        // Verified advance 10,000 (bKash) + due collection 5,000 (Cash) - refund 1,000 (Cash) => Collected = 14,000, Due = 23,500
        $order1 = $workflow->createOrder($salesA, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'discount' => '2000.00',
            'mattress_price' => '3000.00',
            'delivery_charge' => '1500.00',
            'advance_paid' => '10000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $bed->id, 'quantity' => 1, 'unit_price' => '25000.00'],
                ['product_id' => $table->id, 'quantity' => 2, 'unit_price' => '5000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order1);
        $order1 = $workflow->approveOrder($showroom, $order1);
        $order1 = $workflow->collectPreDeliveryDue($showroom, $order1, '5000.00', PaymentMethod::Cash->value, 'Partial due');
        PaymentTransaction::query()->create([
            'order_id' => $order1->id,
            'collected_by_id' => $showroom->id,
            'transaction_type' => TransactionType::Refund,
            'amount' => '1000.00',
            'payment_method' => PaymentMethod::Cash,
            'reference_note' => 'Partial refund',
            'paid_at' => now(),
        ]);

        // Order 2 (Sales A): pending approval, unverified advance 4,000 -> Grand Total = 10,000 + 500 = 10,500; Collected = 0; Due = 10,500
        $order2 = $workflow->createOrder($salesA, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_charge' => '500.00',
            'advance_paid' => '4000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $table->id, 'quantity' => 2, 'unit_price' => '5000.00'],
            ],
        ]);

        // Order 3 (Sales B): approved, NO advance, delivered -> Grand Total = 25,000, Collected = 25,000 (Bank), Due = 0
        $order3 = $workflow->createOrder($salesB, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'advance_paid' => '0.00',
            'advance_payment_method' => null,
            'items' => [
                ['product_id' => $bed->id, 'quantity' => 1, 'unit_price' => '25000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order3);
        $order3 = $workflow->approveOrder($showroom, $order3);
        $order3 = $workflow->markDelivered($showroom, $order3, [
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
            'due_payment_method' => PaymentMethod::Bank->value,
            'full_due_confirmed' => true,
        ]);

        // Order 4 (Sales A): cancelled with verified advance 2,000 -> EXCLUDED from active totals; shown ONLY in cancelled_advance_held
        $order4 = $workflow->createOrder($salesA, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'advance_paid' => '2000.00',
            'advance_payment_method' => PaymentMethod::Nagad->value,
            'items' => [
                ['product_id' => $bed->id, 'quantity' => 1, 'unit_price' => '25000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order4);
        $order4 = $workflow->approveOrder($showroom, $order4);
        $workflow->cancelOrder($admin, $order4, 'Customer cancelled');

        // Order 5 (Sales A): soft-deleted with verified advance 6,000 -> EXCLUDED EVERYWHERE (including cancelled_advance_held)
        $order5 = $workflow->createOrder($salesA, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_charge' => '1000.00',
            'advance_paid' => '6000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $bed->id, 'quantity' => 1, 'unit_price' => '25000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order5);
        $order5 = $workflow->approveOrder($showroom, $order5);
        $workflow->softDeleteOrderBySuperAdmin($admin, $order5, 'Duplicate test order', $order5->invoice_no);

        // Expected company-wide active totals (Order 1 + Order 2 + Order 3):
        // Order Total = 37,500 + 10,500 + 25,000 = 73,000.00
        // Items Total = 35,000 + 10,000 + 25,000 = 70,000.00
        // Collected   = 14,000 + 0 + 25,000      = 39,000.00
        // Due         = 73,000 - 39,000          = 34,000.00
        // Cancelled Advance Held                 = 2,000.00
        $analytics = app(AnalyticsService::class);
        $allInQuery = app(AllInQueryService::class);
        $reports = app(ReportExportService::class);
        $range = $analytics->resolveDateRange('this_month');

        $dash = $analytics->getKpis('this_month');
        $aiqProduct = $allInQuery->queryProductSummary($admin, null, null, 'this_month');
        $aiqCash = $allInQuery->queryCashCollection($admin, null, null, 'this_month');
        [, , $finRows] = $reports->build('financial_summary', 'this_month', null, null, $range);

        // 1. Dashboard === All in Query === Reports
        $this->assertSame('73000.00', $dash['total_order_value']);
        $this->assertSame('39000.00', $dash['total_money_collected']);
        $this->assertSame('34000.00', $dash['pending_collection_on_delivery']);
        $this->assertSame('2000.00', $dash['cancelled_advance_held']);

        $this->assertSame('73000.00', $aiqProduct['summary']['order_total']);
        $this->assertSame('70000.00', $aiqProduct['summary']['model_sales_value']);
        $this->assertSame('39000.00', $aiqProduct['summary']['model_collected']);
        $this->assertSame('34000.00', $aiqProduct['summary']['model_due']);
        $this->assertSame('2000.00', $aiqProduct['summary']['cancelled_advance_held']);
        $this->assertSame(53.4, $aiqProduct['summary']['collected_pct']); // 39000 / 73000 = 53.4%

        // Cash tab excludes cancelled & deleted orders and subtracts refund!
        $this->assertSame('39000.00', $aiqCash['summary']['total_collected']);
        $this->assertSame('2000.00', $aiqCash['summary']['cancelled_advance_held']);

        // Reports Financial Summary matches Dashboard & All in Query
        $this->assertSame('73000.00', $finRows[0][1]);
        $this->assertSame('39000.00', $finRows[2][1]);
        $this->assertSame('34000.00', $finRows[3][1]);
        $this->assertSame('2000.00', $finRows[4][1]);

        // Customer totals match the same rules
        $customerOrders = Order::query()
            ->where('customer_id', $customer->id)
            ->with('paymentTransactions')
            ->get();
        $custStats = (new ViewCustomer)->computeStats($customerOrders);
        $this->assertSame(3, $custStats['orders_count']);
        $this->assertSame(73000.0, $custStats['total_value']);
        $this->assertSame(39000.0, $custStats['paid']);
        $this->assertSame(34000.0, $custStats['due']);

        // SalesManager Dashboard scope: Sales A only sees Order 1 + Order 2 (37,500 + 10,500 = 48,000; Collected = 14,000; Due = 34,000)
        $salesADash = $analytics->getKpis('this_month', null, null, $salesA->id);
        $this->assertSame('48000.00', $salesADash['total_order_value']);
        $this->assertSame('14000.00', $salesADash['total_money_collected']);
        $this->assertSame('34000.00', $salesADash['pending_collection_on_delivery']);

        // Top models excludes cancelled & deleted orders: Bed = 2 pcs (Order 1 + Order 3), Table = 4 pcs (Order 1 + Order 2)
        $topModels = collect($analytics->getTopModels('this_month'))->keyBy('model_code');
        $this->assertSame(2, $topModels['BED-P1']['units']);
        $this->assertSame(4, $topModels['TBL-P2']['units']);

        // 2. Read-only erp:audit-totals command prints MATCH and NEVER prints customer name or phone
        $exitCode = Artisan::call('erp:audit-totals', ['--preset' => 'this_month']);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('RESULT: MATCH', $output);
        $this->assertStringNotContainsString('Sensitive Privacy Name', $output);
        $this->assertStringNotContainsString('01799887766', $output);

        // 3. Restoring Order 5 immediately invalidates cache and brings its totals back (+26,000 total, +6,000 collected, +20,000 due)
        $workflow->restoreOrderBySuperAdmin($admin, $order5->id);

        $dashAfterRestore = $analytics->getKpis('this_month');
        $this->assertSame('99000.00', $dashAfterRestore['total_order_value']);
        $this->assertSame('45000.00', $dashAfterRestore['total_money_collected']);
        $this->assertSame('54000.00', $dashAfterRestore['pending_collection_on_delivery']);
        $this->assertSame('2000.00', $dashAfterRestore['cancelled_advance_held']);

        $shared = app(OrderTotalsService::class)->summarize($range);
        $this->assertSame($dashAfterRestore['total_order_value'], $shared['order_total']);
        $this->assertSame($dashAfterRestore['total_money_collected'], $shared['collected']);
        $this->assertSame($dashAfterRestore['pending_collection_on_delivery'], $shared['due']);
    }
}
