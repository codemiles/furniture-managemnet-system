<?php

namespace Tests\Feature;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\OverdueOrders;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FactoryReadyStock;
use App\Models\ProductCatalog;
use App\Models\PushSubscription;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Services\WebPushService;
use App\Support\ActivityLogPresenter;
use App\Support\ErpDate;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BatchVFixesAndPolishTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role, string $name): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $name,
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.v.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_product_model_view_no_500_all_pages_every_role_and_factory_stock_styles(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $superAdmin = $this->createStaff(UserRole::SuperAdmin, 'Super V');
        $admin = $this->createStaff(UserRole::Admin, 'Admin V');
        $showroom = $this->createStaff(UserRole::ShowroomManager, 'Showroom V');
        $sales = $this->createStaff(UserRole::SalesManager, 'Sales V');
        $factory = $this->createStaff(UserRole::FactoryManager, 'Factory V');

        // Models: (a) with image & used in order, (b) without image & code == name
        $modelWithOrder = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'C-13',
            'category' => 'Chair',
            'standard_price' => '15000.00',
            'thumbnail_url' => 'catalog-thumbnails/sample.webp',
            'is_active' => true,
        ]);

        $modelNoImage = ProductCatalog::query()->create([
            'model_code' => 'SOFA-V2',
            'model_name' => 'Classic Sofa V2',
            'category' => 'Sofa',
            'standard_price' => '28000.00',
            'thumbnail_url' => null,
            'is_active' => true,
        ]);

        ShowroomStock::query()->create(['product_id' => $modelWithOrder->id, 'available_qty' => 5, 'display_qty' => 1]);
        FactoryReadyStock::query()->create(['product_id' => $modelWithOrder->id, 'ready_qty' => 3, 'updated_by_id' => $factory->id]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-V001',
            'full_name' => 'Test Client V',
            'primary_phone' => '01733221100',
            'street_address' => 'Road 1',
            'area_thana' => 'Mirpur',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'advance_paid' => '3000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [['product_id' => $modelWithOrder->id, 'quantity' => 1, 'unit_price' => '15000.00']],
        ]);
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);

        // 1. Tapping a product model USED IN ORDERS (previously threw 500 TypeError) & without image -> 200 OK
        $this->actingAs($superAdmin)
            ->get("/erp/product-catalogs/{$modelWithOrder->id}")
            ->assertOk()
            ->assertSee('C-13')
            ->assertSee('Last ordered');

        $this->actingAs($superAdmin)
            ->get("/erp/product-catalogs/{$modelNoImage->id}")
            ->assertOk()
            ->assertSee('Classic Sofa V2');

        // Product Models list does NOT repeat "C-13 · Chair" when code == name
        $this->actingAs($superAdmin)
            ->get('/erp/product-catalogs')
            ->assertOk()
            ->assertDontSee('C-13 · Chair');

        // 2. Factory Ready Stock has erp-stock-page class + fixed SVG sizes
        $this->flushSession();
        $this->actingAs($factory)
            ->get('/erp/factory-ready-stocks')
            ->assertOk()
            ->assertSee('erp-stock-page', false)
            ->assertSee('width="18" height="18"', false);

        // 1b. Sweep EVERY main page & record page across ALL 5 roles -> ZERO 500 responses!
        $urls = [
            '/erp',
            '/erp/orders',
            "/erp/orders/{$order->id}",
            '/erp/orders/create',
            '/erp/customers',
            "/erp/customers/{$customer->id}",
            '/erp/product-catalogs',
            "/erp/product-catalogs/{$modelWithOrder->id}",
            "/erp/product-catalogs/{$modelWithOrder->id}/edit",
            '/erp/product-categories',
            '/erp/showroom-stocks',
            '/erp/factory-ready-stocks',
            '/erp/raw-materials',
            '/erp/khata-logs',
            '/erp/showroom-expenses',
            '/erp/visitor-leads',
            '/erp/all-in-query',
            '/erp/overdue-orders',
            '/erp/reports',
            '/erp/erp-notifications',
            '/erp/profile',
            '/erp/users',
            '/erp/users/create',
            "/erp/users/{$sales->id}/edit",
            '/erp/activity-logs',
            '/erp/backups',
        ];

        foreach ([$superAdmin, $admin, $showroom, $sales, $factory] as $roleUser) {
            $this->flushSession();
            $this->actingAs($roleUser);
            foreach ($urls as $url) {
                $status = $this->get($url)->getStatusCode();
                $this->assertNotSame(
                    500,
                    $status,
                    "500 Server Error on {$url} as role {$roleUser->role->value}"
                );
                $this->assertContains(
                    $status,
                    [200, 302, 403],
                    "Unexpected status {$status} on {$url} as role {$roleUser->role->value}"
                );
            }
        }
    }

    public function test_overdue_rules_activity_logs_backup_cards_and_push_device_deduplication(): void
    {
        Storage::fake('local');

        $superAdmin = $this->createStaff(UserRole::SuperAdmin, 'Super Admin V');
        $showroom = $this->createStaff(UserRole::ShowroomManager, 'Showroom V');
        $sales = $this->createStaff(UserRole::SalesManager, 'Sales V');

        $product = ProductCatalog::query()->create([
            'model_code' => 'OVD-1',
            'model_name' => 'Overdue Bed',
            'category' => 'Bed',
            'standard_price' => '20000.00',
            'is_active' => true,
        ]);
        ShowroomStock::query()->create(['product_id' => $product->id, 'available_qty' => 20, 'display_qty' => 1]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-V002',
            'full_name' => 'Overdue Client',
            'primary_phone' => '01788990011',
            'street_address' => 'Road 2',
            'area_thana' => 'Uttara',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $today = ErpDate::nowDhaka();

        $makeApproved = function (string $expectedDate) use ($workflow, $sales, $showroom, $customer, $product) {
            $o = $workflow->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
                'expected_delivery_date' => $expectedDate,
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
            ]);
            $workflow->verifyPayment($showroom, $o);

            return $workflow->approveOrder($showroom, $o);
        };

        // Yesterday -> Overdue (1 day late)
        $yesterdayOrder = $makeApproved($today->copy()->subDay()->toDateString());
        // Today -> Due today (NOT overdue!)
        $todayOrder = $makeApproved($today->toDateString());
        // Tomorrow -> Neither
        $tomorrowOrder = $makeApproved($today->copy()->addDay()->toDateString());
        // Delivered late -> Excluded
        $deliveredLate = $makeApproved($today->copy()->subDays(5)->toDateString());
        $workflow->markDelivered($showroom, $deliveredLate, [
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
            'due_payment_method' => PaymentMethod::Cash->value,
            'full_due_confirmed' => true,
        ]);
        // Cancelled late -> Excluded
        $cancelledLate = $makeApproved($today->copy()->subDays(4)->toDateString());
        $workflow->cancelOrder($superAdmin, $cancelledLate, 'Cancelled');
        // Deleted late -> Excluded
        $deletedLate = $makeApproved($today->copy()->subDays(6)->toDateString());
        $workflow->softDeleteOrderBySuperAdmin($superAdmin, $deletedLate, 'Deleted', $deletedLate->invoice_no);

        $this->actingAs($superAdmin);
        $ovd = Livewire::test(OverdueOrders::class);
        $ovdData = $ovd->instance()->overdueData;
        $this->assertSame(1, $ovdData['overdue_total']);
        $this->assertSame(1, $ovdData['counts']['1_3']);
        $this->assertSame(1, $ovdData['counts']['due_today']);
        $ovd->assertSee($yesterdayOrder->invoice_no)
            ->assertSee('1 day late')
            ->assertDontSee($todayOrder->invoice_no)
            ->assertDontSee($tomorrowOrder->invoice_no)
            ->assertDontSee($deliveredLate->invoice_no)
            ->assertDontSee($cancelledLate->invoice_no)
            ->assertDontSee($deletedLate->invoice_no)
            ->call('setBucket', 'due_today')
            ->assertSee($todayOrder->invoice_no)
            ->assertSee('Due today')
            ->call('setBucket', '7_plus')
            ->assertSee('No late deliveries');

        // 4. Activity Logs presenter: readable sentence for login & unknown codes
        $loginLog = ActivityLog::query()->create([
            'user_id' => $superAdmin->id,
            'user_role' => $superAdmin->role->value,
            'action_code' => 'USER_LOGIN',
            'action_summary' => 'Logged in',
        ]);
        $unknownLog = ActivityLog::query()->create([
            'user_id' => $superAdmin->id,
            'user_role' => $superAdmin->role->value,
            'action_code' => 'CUSTOM_FUTURE_EVENT',
            'action_summary' => '',
        ]);
        $this->assertSame('Super Admin V signed in', ActivityLogPresenter::present($loginLog)['sentence']);
        $this->assertSame('Super Admin V custom future event', ActivityLogPresenter::present($unknownLog)['sentence']);

        $this->get('/erp/activity-logs')
            ->assertOk()
            ->assertSee('Super Admin V signed in')
            ->assertSee('Today');

        // 5. Backup page renders card layout & collapsible How it works
        $this->get('/erp/backups')
            ->assertOk()
            ->assertSee('Full Backup')
            ->assertSee('Orders & Customers (CSV)')
            ->assertSee('How it works');

        // 6. Push device deduplication: same phone reconnecting replaces old row instead of duplicating
        $push = app(WebPushService::class);
        $push->subscribe($showroom, 'https://fcm.test/old-ep-1', 'pub1', 'auth1', 'aes128gcm', 'Android Phone');
        $this->assertSame(1, PushSubscription::query()->where('user_id', $showroom->id)->count());

        $push->subscribe($showroom, 'https://fcm.test/new-ep-2', 'pub2', 'auth2', 'aes128gcm', 'Android Phone', 'https://fcm.test/old-ep-1');
        $this->assertSame(1, PushSubscription::query()->where('user_id', $showroom->id)->count());
        $this->assertSame('https://fcm.test/new-ep-2', PushSubscription::query()->where('user_id', $showroom->id)->value('endpoint'));

        // Users list shows "Phone alerts: On" / "Phone alerts: Off" instead of "devices with push: X"
        $this->get('/erp/users')
            ->assertOk()
            ->assertSee('Phone alerts: On')
            ->assertDontSee('devices with push:');
    }
}
