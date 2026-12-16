<?php

namespace Tests\Feature;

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
use App\Models\VisitorLead;
use App\Services\AnalyticsService;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase4PerformanceTest extends TestCase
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

    public function test_lazy_loading_is_prevented_and_resource_pages_render_without_n_plus_one_violations(): void
    {
        Storage::fake('local');
        $this->assertTrue(Model::preventsLazyLoading());

        $superAdmin = $this->createStaff(UserRole::SuperAdmin);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $sales = $this->createStaff(UserRole::SalesManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'PERF-101',
            'model_name' => 'Performance Dining',
            'category' => 'Dining Set',
            'standard_price' => '45000.00',
            'is_active' => true,
        ]);
        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 5,
            'display_qty' => 1,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9901',
            'full_name' => 'Performance Client',
            'primary_phone' => '01766554433',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->subDay()->toDateString(),
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '45000.00']],
        ]);
        $order = $workflow->requestCorrection($showroom, $order, 'Clarify size');
        $order = $workflow->resubmitOrder($sales, $order, 'Regular size confirmed');
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);

        KhataLog::query()->create([
            'factory_manager_id' => $factory->id,
            'entry_date' => now()->toDateString(),
            'category' => 'Mistri Hajira / Labor',
            'total_amount' => '1200.00',
            'photo_urls' => ['khata-photos/p.jpg'],
            'is_verified_by_admin' => true,
            'verified_by_id' => $superAdmin->id,
            'verified_at' => now(),
        ]);
        ShowroomExpense::query()->create([
            'showroom_manager_id' => $showroom->id,
            'expense_date' => now()->toDateString(),
            'expense_head' => 'Tea',
            'amount' => '200.00',
        ]);
        VisitorLead::query()->create([
            'showroom_manager_id' => $showroom->id,
            'visitor_name' => 'Lead Guest',
            'phone' => '01812341234',
        ]);

        $this->actingAs($superAdmin);
        $this->get('/erp')->assertOk();
        $this->get('/erp/orders')->assertOk();
        $this->get("/erp/orders/{$order->id}")->assertOk();
        $this->get('/erp/showroom-stocks')->assertOk();
        $this->get('/erp/khata-logs')->assertOk();
        $this->get('/erp/showroom-expenses')->assertOk();
        $this->get('/erp/visitor-leads')->assertOk();
        $this->get('/erp/activity-logs')->assertOk();
        $this->get('/erp/overdue-orders')->assertOk();
    }

    public function test_dashboard_kpis_cache_eliminates_repeat_queries_and_invalidates_on_mutations(): void
    {
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $analytics = app(AnalyticsService::class);

        ShowroomExpense::query()->create([
            'showroom_manager_id' => $showroom->id,
            'expense_date' => ErpDate::nowDhaka()->toDateString(),
            'expense_head' => 'Utility',
            'amount' => '500.00',
        ]);

        // First call computes & caches
        $first = $analytics->getKpis('this_month');
        $this->assertSame('500.00', $first['recorded_expenses']);

        // Second call must hit cache with 0 database queries
        DB::enableQueryLog();
        DB::flushQueryLog();
        $second = $analytics->getKpis('this_month');
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $queryCount);
        $this->assertSame($first, $second);

        // Mutating an expense immediately flushes cache version and returns fresh total
        ShowroomExpense::query()->create([
            'showroom_manager_id' => $showroom->id,
            'expense_date' => ErpDate::nowDhaka()->toDateString(),
            'expense_head' => 'Tea',
            'amount' => '250.00',
        ]);

        $third = $analytics->getKpis('this_month');
        $this->assertSame('750.00', $third['recorded_expenses']);
    }

    public function test_performance_indexes_exist_on_hot_tables(): void
    {
        $this->assertTrue(Schema::hasIndex('orders', 'idx_orders_deleted_approved_status'));
        $this->assertTrue(Schema::hasIndex('orders', 'idx_orders_deleted_source_approved'));
        $this->assertTrue(Schema::hasIndex('orders', 'idx_orders_deleted_created_at'));
        $this->assertTrue(Schema::hasIndex('payment_transactions', 'idx_pay_trx_paid_type_method'));
        $this->assertTrue(Schema::hasIndex('notifications', 'idx_notif_user_read_id'));
        $this->assertTrue(Schema::hasIndex('notifications', 'idx_notif_role_read_id'));
        $this->assertTrue(Schema::hasIndex('activity_logs', 'idx_activity_role_id'));
    }
}
