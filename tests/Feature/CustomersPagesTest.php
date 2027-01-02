<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CustomersPagesTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        $user = User::query()->create([
            'name' => $role->label(),
            'email' => $email,
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => bcrypt('StrongPass@123!'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_role_permissions_for_customers_list_and_details_pages(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = $this->makeUser(UserRole::SuperAdmin, 'cust-super@example.com');
        $admin = $this->makeUser(UserRole::Admin, 'cust-admin@example.com');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'cust-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'cust-sales@example.com');
        $factory = $this->makeUser(UserRole::FactoryManager, 'cust-factory@example.com');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0002',
            'full_name' => 'Rahim Uddin',
            'primary_phone' => '01711223344',
            'alt_phone' => '01811223344',
            'street_address' => 'House 12, Road 4',
            'area_thana' => 'Dhanmondi',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'SOFA-501',
            'model_name' => 'Imperial Sofa',
            'category' => 'Sofa',
            'standard_price' => 45000,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-7001',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => 'Dhanmondi, Dhaka',
            'sub_total' => 45000,
            'discount' => 0,
            'delivery_charge' => 0,
            'grand_total' => 45000,
            'advance_paid' => 33000,
            'due_amount' => 12000,
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::InProduction,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'model_code_snapshot' => $product->model_code,
            'model_name_snapshot' => $product->model_name,
            'quantity' => 1,
            'unit_price' => 45000,
            'line_total' => 45000,
        ]);

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'collected_by_id' => $showroom->id,
            'transaction_type' => TransactionType::Advance,
            'amount' => '33000.00',
            'payment_method' => PaymentMethod::Cash,
            'paid_at' => now(),
        ]);

        // Factory Manager cannot view Customers list or details
        $this->actingAs($factory)->get('/erp/customers')->assertForbidden();
        $this->actingAs($factory)->get("/erp/customers/{$customer->id}")->assertForbidden();

        // Super Admin & Admin: can view list & details, see money, + New Customer & + New Order; Super Admin also sees Edit
        foreach ([$superAdmin, $admin] as $adminUser) {
            $this->flushSession();
            $this->actingAs($adminUser)
                ->get('/erp/customers')
                ->assertOk()
                ->assertSee('Customers')
                ->assertSee('Rahim Uddin')
                ->assertSee('CUST-0002')
                ->assertSee('Dhanmondi, Dhaka')
                ->assertSee('৳ 12,000')
                ->assertSee('https://wa.me/8801711223344')
                ->assertSee('erp-cust-new-btn');

            $detailResp = $this->actingAs($adminUser)
                ->get("/erp/customers/{$customer->id}")
                ->assertOk()
                ->assertSee('Rahim Uddin')
                ->assertSee('01711223344')
                ->assertSee('01811223344')
                ->assertSee('House 12, Road 4, Dhanmondi, Dhaka')
                ->assertSee('৳ 45,000')
                ->assertSee('৳ 33,000')
                ->assertSee('৳ 12,000')
                ->assertSee('INV-7001')
                ->assertSee('SOFA-501')
                ->assertSee('New Order for this customer');

            if ($adminUser->isRole(UserRole::SuperAdmin)) {
                $detailResp->assertSee('erp-cview-edit-btn');
            } else {
                $detailResp->assertDontSee('erp-cview-edit-btn');
            }
        }

        // Showroom & Sales: can view list & details, see money, CAN create (+ New), CAN edit, CAN + New Order
        foreach ([$showroom, $sales] as $staffUser) {
            $this->flushSession();
            $this->actingAs($staffUser)
                ->get('/erp/customers')
                ->assertOk()
                ->assertSee('Customers')
                ->assertSee('Rahim Uddin')
                ->assertSee('erp-cust-new-btn')
                ->assertSee('৳ 12,000');

            $this->actingAs($staffUser)
                ->get("/erp/customers/{$customer->id}")
                ->assertOk()
                ->assertSee('erp-cview-edit-btn')
                ->assertSee('New Order for this customer')
                ->assertSee("/erp/orders/create?customer_id={$customer->id}");
        }
    }

    public function test_customers_search_sort_quick_chips_and_empty_states(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeUser(UserRole::SalesManager, 'cust-ops@example.com');

        // Empty list state
        Livewire::actingAs($sales)
            ->test(ListCustomers::class)
            ->assertSee('No customers found')
            ->assertSee('+ New Customer');

        $cPaid = Customer::query()->create([
            'customer_code' => 'CUST-0010',
            'full_name' => 'Anisur Rahman',
            'primary_phone' => '01722000010',
            'alt_phone' => '01922000010',
            'area_thana' => 'Uttara',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $cDue = Customer::query()->create([
            'customer_code' => 'CUST-0011',
            'full_name' => 'Zahirul Islam',
            'primary_phone' => '01722000011',
            'area_thana' => 'Mirpur',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $cNone = Customer::query()->create([
            'customer_code' => 'CUST-0012',
            'full_name' => 'Kamal Hossain',
            'primary_phone' => '01722000012',
            'created_by_id' => $sales->id,
        ]);

        Order::query()->create([
            'invoice_no' => 'INV-8001',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $cPaid->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Uttara, Dhaka',
            'sub_total' => 20000,
            'discount' => 0,
            'delivery_charge' => 0,
            'grand_total' => 20000,
            'advance_paid' => 20000,
            'due_amount' => 0,
            'payment_status' => PaymentStatus::AllPaid,
            'internal_status' => OrderStatus::Delivered,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        Order::query()->create([
            'invoice_no' => 'INV-8002',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $cDue->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Mirpur, Dhaka',
            'sub_total' => 30000,
            'discount' => 0,
            'delivery_charge' => 0,
            'grand_total' => 30000,
            'advance_paid' => 10000,
            'due_amount' => 20000,
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::InProduction,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        Livewire::actingAs($sales)
            ->test(ListCustomers::class)
            // Name A-Z sort
            ->call('setSort', 'name_asc')
            ->assertSeeInOrder(['Anisur Rahman', 'Kamal Hossain', 'Zahirul Islam'])
            // Highest due sort puts Zahirul first
            ->call('setSort', 'highest_due')
            ->assertSeeInOrder(['Zahirul Islam', 'Anisur Rahman'])
            // Quick chip: Has due
            ->call('setQuickFilter', 'has_due')
            ->assertSee('Zahirul Islam')
            ->assertDontSee('Anisur Rahman')
            ->assertDontSee('Kamal Hossain')
            // Quick chip: No orders yet
            ->call('setQuickFilter', 'no_orders')
            ->assertSee('Kamal Hossain')
            ->assertDontSee('Zahirul Islam')
            // Search by alt phone
            ->call('setQuickFilter', 'all')
            ->set('search', '01922000010')
            ->assertSee('Anisur Rahman')
            ->assertDontSee('Zahirul Islam')
            // Search no match empty state
            ->set('search', 'NOBODY-999')
            ->assertSee('No customers match your search')
            ->assertSee('Clear')
            ->call('clearFilters')
            ->assertSee('Anisur Rahman');
    }
}
