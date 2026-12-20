<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AllInQueryService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Step55AdminVsSuperAdminRolesTest extends TestCase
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

    public function test_super_admin_exclusively_controls_users_and_activity_logs_while_admin_is_blocked(): void
    {
        $admin = $this->createStaff(UserRole::Admin);
        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $this->assertFalse(Gate::forUser($admin)->allows('viewAny', User::class));
        $this->assertFalse(Gate::forUser($admin)->allows('create', User::class));
        $this->assertFalse(Gate::forUser($admin)->allows('viewAny', ActivityLog::class));

        $this->assertTrue(Gate::forUser($superAdmin)->allows('viewAny', User::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('create', User::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('viewAny', ActivityLog::class));

        $this->actingAs($admin)->get('/erp/users')->assertForbidden();
        $this->actingAs($admin)->get('/erp/users/create')->assertForbidden();
        $this->actingAs($admin)->get('/erp/activity-logs')->assertForbidden();
        $this->actingAs($admin)->get('/erp/backups')->assertForbidden();
        $this->flushSession();

        $this->actingAs($superAdmin)->get('/erp/users')->assertOk();
        $this->actingAs($superAdmin)->get('/erp/users/create')->assertOk();
        $this->actingAs($superAdmin)->get('/erp/activity-logs')->assertOk();
        $this->actingAs($superAdmin)->get('/erp/backups')->assertOk();
    }

    public function test_admin_can_run_daily_operations_reports_query_catalog_khata_and_cancellations(): void
    {
        Storage::fake('local');
        $admin = $this->createStaff(UserRole::Admin);
        $sales = $this->createStaff(UserRole::SalesManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        // Dashboard, All in Query (all 5 modes), Overdue Orders, Reports & Financial CSV Export
        $this->actingAs($admin)
            ->get('/erp')
            ->assertOk()
            ->assertSee('Reports & Export')
            ->assertSee('All in Query')
            ->assertDontSee('Manage Staff');

        $this->assertSame(
            ['product', 'cash', 'customer', 'delivery', 'expense'],
            array_keys(app(AllInQueryService::class)->allowedModesForUser($admin))
        );

        $this->actingAs($admin)->get('/erp/all-in-query')->assertOk();
        $this->actingAs($admin)->get('/erp/overdue-orders')->assertOk();
        $this->actingAs($admin)->get('/erp/reports')->assertOk();
        $this->actingAs($admin)->get('/erp/reports/export?type=financial_summary&format=csv')->assertOk();
        $this->actingAs($admin)->get('/erp/orders')->assertOk();
        $this->actingAs($admin)->get('/erp/customers')->assertOk();
        $this->actingAs($admin)->get('/erp/product-catalogs')->assertOk();
        $this->actingAs($admin)->get('/erp/product-categories')->assertOk();
        $this->actingAs($admin)->get('/erp/showroom-stocks')->assertOk();
        $this->actingAs($admin)->get('/erp/raw-materials')->assertOk();
        $this->actingAs($admin)->get('/erp/khata-logs')->assertOk();
        $this->actingAs($admin)->get('/erp/showroom-expenses')->assertOk();
        $this->actingAs($admin)->get('/erp/visitor-leads')->assertOk();
        $this->actingAs($admin)->get('/erp/erp-notifications')->assertOk();

        // Catalog & Category Edit
        $category = ProductCategory::query()->create(['name' => 'Sofa Set', 'is_active' => true]);
        $product = ProductCatalog::query()->create([
            'model_code' => 'ADM-101',
            'model_name' => 'Admin Test Sofa',
            'category' => 'Sofa Set',
            'standard_price' => '35000.00',
            'is_active' => true,
        ]);

        $this->assertTrue(Gate::forUser($admin)->allows('update', $product));
        $this->assertTrue(Gate::forUser($admin)->allows('update', $category));

        $this->actingAs($admin)->get("/erp/product-catalogs/{$product->id}/edit")->assertOk();
        $this->actingAs($admin)->get("/erp/product-categories/{$category->id}/edit")->assertOk();

        // Khata verification
        $khata = KhataLog::query()->create([
            'factory_manager_id' => $factory->id,
            'entry_date' => now()->toDateString(),
            'category' => 'Mistri Hajira',
            'short_note' => 'Daily wage',
            'photo_urls' => ['khata/test.jpg'],
            'is_verified_by_admin' => false,
        ]);
        $this->assertTrue(Gate::forUser($admin)->allows('verify', $khata));

        // Order cancellation by Admin
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-7001',
            'full_name' => 'Admin Cancel Customer',
            'primary_phone' => '01722334455',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'Dhaka',
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '35000.00'],
            ],
        ]);

        $cancelled = $workflow->cancelOrder($admin, $order, 'Cancelled by Admin test', false);
        $this->assertSame('cancelled', $cancelled->internal_status->value);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::SuperAdmin->value,
            'entity_id' => $order->id,
            'title' => "Order Cancelled: {$order->invoice_no}",
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::Admin->value,
            'entity_id' => $order->id,
            'title' => "Order Cancelled: {$order->invoice_no}",
        ]);
        // Mirrored operational notification reaches Admin as well as Super Admin
        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::Admin->value,
            'entity_id' => $order->id,
            'title' => 'New Order',
        ]);
    }
}
