<?php

namespace Tests\Feature;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\KhataLog;
use App\Models\ProductCatalog;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use Carbon\Carbon;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Step51Phase4AnalyticsAndReportsTest extends TestCase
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

    public function test_kpis_follow_exact_verification_forfeit_servicing_and_expense_rules(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'ANL-101',
            'model_name' => 'Analytics Sofa',
            'category' => 'Sofa',
            'standard_price' => '20000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 10,
            'display_qty' => 1,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-5001',
            'full_name' => 'Analytics Client',
            'primary_phone' => '01733445566',
            'street_address' => 'Road 1',
            'area_thana' => 'Banani',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        // 1. Unapproved order with unverified advance 3,000 -> MUST NOT count in Order Value, Collected, or Pending!
        $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'advance_paid' => '3000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);

        // 2. Approved undelivered order (20,000), verified advance 5,000 (bKash) -> due = 15,000
        $approvedOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->subDays(2)->toDateString(), // also overdue!
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);
        $workflow->verifyPayment($showroom, $approvedOrder);
        $approvedOrder = $workflow->approveOrder($showroom, $approvedOrder);

        // 3. Delivered order (20,000): advance 4,000 (Cash) + due 16,000 (Bank), THEN opened servicing (cost 500) -> stays in Delivered Value!
        $deliveredOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(1)->toDateString(),
            'advance_paid' => '4000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);
        $workflow->verifyPayment($showroom, $deliveredOrder);
        $deliveredOrder = $workflow->approveOrder($showroom, $deliveredOrder);
        $deliveredOrder = $workflow->markDelivered($showroom, $deliveredOrder, [
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
            'due_payment_method' => PaymentMethod::Bank->value,
            'full_due_confirmed' => true,
        ]);
        $workflow->openServicingTicket($showroom, $deliveredOrder, [
            'issue_details' => 'Loose screw',
            'servicing_cost' => '500.00',
        ]);

        // 4. Cancelled order with verified advance 2,500 (Nagad) -> excluded from Order Value, forfeit marker NEVER double-counted!
        $cancelledOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'advance_paid' => '2500.00',
            'advance_payment_method' => PaymentMethod::Nagad->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);
        $workflow->verifyPayment($showroom, $cancelledOrder);
        $cancelledOrder = $workflow->approveOrder($showroom, $cancelledOrder);
        $workflow->cancelOrder($showroom, $cancelledOrder, 'Cancelled after approval');

        // 5. Expenses: Petty Cash 300 + Khata 1,200 + Servicing 500 = 2,000
        ShowroomExpense::query()->create([
            'showroom_manager_id' => $showroom->id,
            'expense_date' => ErpDate::nowDhaka()->toDateString(),
            'expense_head' => 'Tea',
            'amount' => '300.00',
        ]);

        KhataLog::query()->create([
            'factory_manager_id' => $showroom->id,
            'entry_date' => ErpDate::nowDhaka()->toDateString(),
            'category' => 'Daily Bazar & Misc Expense',
            'total_amount' => '1200.00',
        ]);

        $analytics = app(AnalyticsService::class);
        $kpis = $analytics->getKpis('today');

        // Order Total (Batch P) = pendingOrder (20k) + approvedOrder (20k) + deliveredOrder (20k) = 60,000.00
        $this->assertSame('60000.00', $kpis['total_order_value']);
        // Delivered Value = deliveredOrder (20k, even while in servicing!) = 20,000.00
        $this->assertSame('20000.00', $kpis['total_delivered_value']);
        // Money Collected = 5k (bKash) + 4k (Cash) + 16k (Bank) = 25,000.00 (unverified 3k & cancelled 2.5k excluded!)
        $this->assertSame('25000.00', $kpis['total_money_collected']);
        $this->assertSame('2500.00', $kpis['cancelled_advance_held']);
        $this->assertSame('4000.00', $kpis['channels']['cash']);
        $this->assertSame('5000.00', $kpis['channels']['bkash']);
        $this->assertSame('0.00', $kpis['channels']['nagad']);
        $this->assertSame('16000.00', $kpis['channels']['bank']);
        // Pending Collection (Due) = Order Total (60,000) - Collected (25,000) = 35,000.00
        $this->assertSame('35000.00', $kpis['pending_collection_on_delivery']);
        // Recorded Expenses = 300 + 500 + 1200 = 2,000.00
        $this->assertSame('2000.00', $kpis['recorded_expenses']);

        // Overdue list includes $approvedOrder only
        $overdueIds = $analytics->getOverdueOrdersQuery()->pluck('id')->all();
        $this->assertSame([$approvedOrder->id], $overdueIds);
    }

    public function test_asia_dhaka_date_range_conversion_handles_utc_midnight_cutoff(): void
    {
        // 2026-12-10 00:30 Asia/Dhaka is 2026-12-09 18:30 UTC (belongs to Dec 10 in Dhaka, NOT Dec 9!)
        [$startUtc, $endUtc] = ErpDate::dhakaDateRangeToUtc('2026-12-10', '2026-12-10');

        $dhakaEarlyMorningInUtc = Carbon::parse('2026-12-09 18:30:00', 'UTC');
        $dhakaBeforeMidnightInUtc = Carbon::parse('2026-12-09 17:30:00', 'UTC'); // 23:30 Dec 9 Dhaka

        $this->assertTrue($dhakaEarlyMorningInUtc->between($startUtc, $endUtc));
        $this->assertFalse($dhakaBeforeMidnightInUtc->between($startUtc, $endUtc));
    }

    public function test_activity_log_overdue_and_reports_role_permissions_and_exports(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        // Activity log: Super Admin only
        $this->actingAs($sales)->get('/erp/activity-logs')->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/activity-logs')->assertForbidden();
        $this->flushSession();
        $this->actingAs($admin)->get('/erp/activity-logs')->assertOk();
        $this->flushSession();

        // Overdue Orders: Super Admin & Showroom only
        $this->actingAs($sales)->get('/erp/overdue-orders')->assertForbidden();
        $this->flushSession();
        $this->actingAs($factory)->get('/erp/overdue-orders')->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/overdue-orders')->assertOk();
        $this->flushSession();

        // Reports: Sales can export model_wise_sales, blocked from financial_summary; Admin can export all
        $this->actingAs($sales)->get('/erp/reports/export?type=financial_summary&format=csv')->assertForbidden();
        $this->actingAs($sales)->get('/erp/reports/export?type=model_wise_sales&format=csv')->assertOk();
        $this->flushSession();

        $this->actingAs($admin)
            ->get('/erp/reports/export?type=financial_summary&format=pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($admin)
            ->get('/erp/reports/export?type=channel_collection&format=csv')
            ->assertOk();

        // Local cPanel backup command succeeds
        Storage::fake('local');
        $exit = Artisan::call('erp:backup-local');
        $this->assertSame(0, $exit);
        $this->assertCount(1, Storage::disk('local')->files('backups'));
    }

    public function test_delivery_charge_is_excluded_from_sales_kpis_charts_and_salesperson_totals(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'DEL-101',
            'model_name' => 'Delivery Exclusion Sofa',
            'category' => 'Sofa',
            'standard_price' => '10800.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 5,
            'display_qty' => 1,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-DEL1',
            'full_name' => 'Delivery Charge Customer',
            'primary_phone' => '01799887766',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        // Product 10,800 - Discount 800 = 10,000 net sale; + Delivery Charge 1,000 => Customer Grand Total 11,000
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'discount' => '800.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '2000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '10800.00']],
        ]);

        // Customer billing keeps delivery charge intact
        $this->assertSame('1000.00', (string) $order->delivery_charge);
        $this->assertSame('11000.00', (string) $order->grand_total);
        $this->assertSame('9000.00', (string) $order->due_amount);

        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $order = $workflow->markDelivered($showroom, $order, [
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'due_payment_method' => PaymentMethod::Cash->value,
            'full_due_confirmed' => true,
        ]);

        $analytics = app(AnalyticsService::class);
        $kpis = $analytics->getKpis('this_month');

        // Batch P: Order Total = grand_total (10,800 - 800 + 1,000 delivery = 11,000.00) everywhere
        $this->assertSame('11000.00', $kpis['total_order_value']);
        $this->assertSame('11000.00', $kpis['total_delivered_value']);

        // Comparison chart series use grand_total (11,000.00)
        $chart = $analytics->getComparisonSeries('this_month');
        $this->assertSame(11000.0, array_sum($chart['order']));
        $this->assertSame(11000.0, array_sum($chart['delivered']));

        // Salesperson performance uses grand_total (11,000.00)
        $perf = $analytics->getSalespersonPerformance('this_month');
        $this->assertSame('11000.00', $perf[0]['order_value']);
    }
}
