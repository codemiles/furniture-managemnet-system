<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\ErpNotificationResource\Pages\ListErpNotifications;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrdersAndNotificationsPagesTest extends TestCase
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

    public function test_orders_list_role_scoping_chips_overdue_and_factory_money_hiding(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = $this->makeUser(UserRole::SuperAdmin, 'ord-super@example.com');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'ord-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'ord-sales@example.com');
        $factory = $this->makeUser(UserRole::FactoryManager, 'ord-factory@example.com');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0050',
            'full_name' => 'Nusrat Jahan',
            'primary_phone' => '01755000050',
            'created_by_id' => $sales->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'DIN-301',
            'model_name' => 'Royal Dining',
            'category' => 'Dining Set',
            'standard_price' => 59000,
            'is_active' => true,
        ]);

        // Overdue factory order (in production)
        $factoryOrder = Order::query()->create([
            'invoice_no' => 'INV-9001',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->subDays(3)->toDateString(),
            'delivery_location' => 'Dhaka',
            'sub_total' => 59000,
            'discount' => 0,
            'delivery_charge' => 0,
            'grand_total' => 59000,
            'advance_paid' => 15000,
            'due_amount' => 44000,
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::InProduction,
            'is_payment_verified' => true,
            'approved_at' => now()->subDays(5),
        ]);

        OrderItem::query()->create([
            'order_id' => $factoryOrder->id,
            'product_id' => $product->id,
            'model_code_snapshot' => 'DIN-301',
            'model_name_snapshot' => 'Royal Dining',
            'quantity' => 1,
            'unit_price' => 59000,
            'line_total' => 59000,
        ]);

        // Pending approval order (hidden from Factory Manager)
        Order::query()->create([
            'invoice_no' => 'INV-9002',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'sub_total' => 25000,
            'discount' => 0,
            'delivery_charge' => 0,
            'grand_total' => 25000,
            'advance_paid' => 5000,
            'due_amount' => 20000,
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::PendingApproval,
            'is_payment_verified' => false,
        ]);

        // Factory Manager: sees only approved factory order (overdue in All/Overdue), NO money at all, NO + New button, factory-only chips
        $this->actingAs($factory)
            ->get('/erp/orders?activeTab=all')
            ->assertOk()
            ->assertSee('Orders')
            ->assertSee('INV-9001')
            ->assertDontSee('INV-9002')
            ->assertDontSee('৳ 59,000')
            ->assertDontSee('৳ 44,000')
            ->assertDontSee('erp-ord-new-btn')
            ->assertSee('Production Started')
            ->assertDontSee('Pending Approval');

        // Showroom & Sales: see money in Bangladeshi format, Overdue badge, + New button
        foreach ([$showroom, $sales] as $staff) {
            $this->flushSession();
            $this->actingAs($staff)
                ->get('/erp/orders?activeTab=all')
                ->assertOk()
                ->assertSee('INV-9001')
                ->assertSee('INV-9002')
                ->assertSee('৳ 59,000')
                ->assertSee('৳ 44,000')
                ->assertSee('DIN-301 ×1')
                ->assertSee('Overdue')
                ->assertSee('erp-ord-new-btn');
        }

        // Super Admin: sees money, NO + New button
        $this->flushSession();
        $this->actingAs($superAdmin)
            ->get('/erp/orders?activeTab=all')
            ->assertOk()
            ->assertSee('INV-9001')
            ->assertSee('৳ 59,000')
            ->assertDontSee('erp-ord-new-btn');

        // Chip filtering & search & empty states
        Livewire::actingAs($showroom)
            ->test(ListOrders::class)
            ->call('setStatusChip', 'pending')
            ->assertSee('INV-9002')
            ->assertDontSee('INV-9001')
            ->call('setStatusChip', 'overdue')
            ->assertSee('INV-9001')
            ->assertDontSee('INV-9002')
            ->call('setStatusChip', 'all')
            ->set('search', 'NO-MATCH-9999')
            ->assertSee('No orders match your search')
            ->call('clearFilters')
            ->assertSee('INV-9002');
    }

    public function test_notifications_list_grouping_tap_to_read_mark_all_read_and_empty_state(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $showroom = $this->makeUser(UserRole::ShowroomManager, 'notif-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'notif-sales@example.com');

        // Empty state first
        Livewire::actingAs($showroom)
            ->test(ListErpNotifications::class)
            ->assertSee("You're all caught up", false);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0060',
            'full_name' => 'Kamrul Hasan',
            'primary_phone' => '01766000060',
            'created_by_id' => $sales->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-9100',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'sub_total' => 20000,
            'discount' => 0,
            'delivery_charge' => 0,
            'grand_total' => 20000,
            'advance_paid' => 5000,
            'due_amount' => 15000,
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::PendingApproval,
            'is_payment_verified' => false,
        ]);

        $todayNotif = ErpNotification::query()->create([
            'recipient_user_id' => $showroom->id,
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'New order INV-9100',
            'message' => 'Kamrul Hasan · by Sales Manager',
            'entity_type' => 'order',
            'entity_id' => $order->id,
            'is_read' => false,
        ]);

        $olderNotif = ErpNotification::query()->create([
            'recipient_user_id' => $showroom->id,
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'Order approved · INV-9100',
            'message' => 'Older alert',
            'entity_type' => 'order',
            'entity_id' => $order->id,
            'is_read' => false,
        ]);
        $olderNotif->forceFill(['created_at' => now()->subDays(3)])->save();

        Livewire::actingAs($showroom)
            ->test(ListErpNotifications::class)
            ->assertSee('Notifications')
            ->assertSee('2 new')
            ->assertSee('Mark all read')
            ->assertSee('NEW')
            ->assertSee('Order submitted')
            ->assertSee('INV-9100')
            ->call('openNotification', $todayNotif->id)
            ->assertDispatched('erp-unread-count-updated', count: 1)
            ->assertRedirect(OrderResource::getUrl('view', ['record' => $order]));

        $this->assertTrue($todayNotif->fresh()->is_read);
        $this->assertFalse($olderNotif->fresh()->is_read);

        // Toggle read back to unread, then Mark all read -> hides Mark all read & shows All caught up ✓
        Livewire::actingAs($showroom)
            ->test(ListErpNotifications::class)
            ->assertSee('NEW')
            ->assertSee('EARLIER')
            ->assertSee('Today')
            ->assertSee('1 new')
            ->call('toggleRead', $todayNotif->id)
            ->assertDispatched('erp-unread-count-updated', count: 2)
            ->call('markAllRead')
            ->assertDispatched('erp-unread-count-updated', count: 0)
            ->assertSee('All caught up', false)
            ->assertDontSee('Mark all read')
            ->assertSee('EARLIER')
            ->assertSee('Older')
            ->call('setFilterTab', 'unread')
            ->assertSee("You're all caught up", false);

        $this->assertTrue($olderNotif->fresh()->is_read);
    }
}
