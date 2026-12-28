<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\OrderWorkflowService;
use App\Services\ReportExportService;
use App\Support\DeliveryCountdown;
use App\Support\ErpDate;
use Carbon\Carbon;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class BatchFPolishTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchFPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_delivery_countdown_handles_all_states_and_asia_dhaka_midnight_boundary(): void
    {
        // 2026-12-27 18:10 UTC == 2026-12-28 00:10 Asia/Dhaka!
        $dhakaAfterMidnightUtc = Carbon::parse('2026-12-27 18:10:00', 'UTC');

        $makeOrder = static function (?string $date, OrderStatus $status = OrderStatus::InProduction, ?Carbon $deliveredAt = null, bool $trashed = false): Order {
            $order = new Order;
            $order->internal_status = $status;
            $order->expected_delivery_date = $date ? Carbon::parse($date) : null;
            $order->delivered_at = $deliveredAt;
            $order->deleted_at = $trashed ? now() : null;

            return $order;
        };

        // Due 2026-12-28 is "Due today" in Dhaka at 18:10 UTC (even though UTC is still Dec 27!)
        $dueToday = DeliveryCountdown::forOrder($makeOrder('2026-12-28'), $dhakaAfterMidnightUtc);
        $this->assertSame('Due today', $dueToday['text']);
        $this->assertSame('rose', $dueToday['tone']);

        $tomorrow = DeliveryCountdown::forOrder($makeOrder('2026-12-29'), $dhakaAfterMidnightUtc);
        $this->assertSame('Tomorrow', $tomorrow['text']);
        $this->assertSame('amber', $tomorrow['tone']);

        $threeDays = DeliveryCountdown::forOrder($makeOrder('2026-12-31'), $dhakaAfterMidnightUtc);
        $this->assertSame('3 days left', $threeDays['text']);
        $this->assertSame('amber', $threeDays['tone']);

        $tenDays = DeliveryCountdown::forOrder($makeOrder('2027-01-07'), $dhakaAfterMidnightUtc);
        $this->assertSame('10 days left', $tenDays['text']);
        $this->assertSame('calm', $tenDays['tone']);

        $overdueTwo = DeliveryCountdown::forOrder($makeOrder('2026-12-26'), $dhakaAfterMidnightUtc);
        $this->assertSame('Overdue by 2 days', $overdueTwo['text']);
        $this->assertSame('rose', $overdueTwo['tone']);

        $delivered = DeliveryCountdown::forOrder(
            $makeOrder('2026-12-28', OrderStatus::Delivered, Carbon::parse('2026-12-27 12:00:00', 'UTC')),
            $dhakaAfterMidnightUtc
        );
        $this->assertSame('Delivered 27 Dec', $delivered['text']);
        $this->assertSame('calm', $delivered['tone']);

        $this->assertNull(DeliveryCountdown::forOrder($makeOrder('2026-12-28', OrderStatus::Cancelled), $dhakaAfterMidnightUtc));
        $this->assertNull(DeliveryCountdown::forOrder($makeOrder('2026-12-28', OrderStatus::InProduction, null, true), $dhakaAfterMidnightUtc));
    }

    public function test_super_admin_soft_delete_restore_sequence_and_totals_and_reminders(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $admin = $this->createUser(UserRole::Admin, 'admin.bf@rahima.test', '01777000001', 'Admin Staff');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.bf@rahima.test', '01777000002', 'Showroom Staff');
        $sales = $this->createUser(UserRole::SalesManager, 'sales.bf@rahima.test', '01777000003', 'Sales Staff');

        $product = ProductCatalog::query()->create([
            'model_code' => 'BF-101',
            'model_name' => 'Batch F Sofa',
            'category' => 'Sofa',
            'standard_price' => '15000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-BF01',
            'full_name' => 'Batch F Customer',
            'primary_phone' => '01777001122',
            'street_address' => 'Mirpur',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $tomorrowDhaka = ErpDate::nowDhaka()->addDay()->toDateString();

        // Active order 1 (approved, 15,000, advance 5,000)
        $order1 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => $tomorrowDhaka,
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '15000.00']],
        ]);
        $workflow->verifyPayment($showroom, $order1);
        $order1 = $workflow->approveOrder($showroom, $order1);

        // Cancelled order 2 (approved then cancelled, verified advance 3,000)
        $order2 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => $tomorrowDhaka,
            'advance_paid' => '3000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '15000.00']],
        ]);
        $workflow->verifyPayment($showroom, $order2);
        $order2 = $workflow->approveOrder($showroom, $order2);
        $workflow->cancelOrder($showroom, $order2, 'Customer cancelled');

        // 1. Cancelled order is excluded from Total Order Value, Total Money Collected, and Pending,
        //    and shown only in informational cancelled_advance_held / Financial Summary report
        $analytics = app(AnalyticsService::class);
        $kpis = $analytics->getKpis('today');
        $this->assertSame('15000.00', $kpis['total_order_value']);
        $this->assertSame('5000.00', $kpis['total_money_collected']);
        $this->assertSame('10000.00', $kpis['pending_collection_on_delivery']);
        $this->assertSame('3000.00', $kpis['cancelled_advance_held']);

        [, , $finRows] = app(ReportExportService::class)->build('financial_summary', 'today', null, null, $kpis['range']);
        $this->assertTrue(collect($finRows)->contains(fn (array $r): bool => str_contains($r[0], 'Advance held on cancelled orders') && $r[1] === '3000.00'));

        // 2. Non-super-admin CANNOT soft-delete
        try {
            $workflow->softDeleteOrderBySuperAdmin($admin, $order1, 'Trying to delete', $order1->invoice_no);
            $this->fail('Admin must not be allowed to soft-delete orders.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 3. Wrong invoice confirmation fails
        try {
            $workflow->softDeleteOrderBySuperAdmin($superAdmin, $order1, 'Mistake', 'WRONG-999');
            $this->fail('Wrong invoice number must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        // 4. Super Admin soft-deletes $order1 -> items & payments stay intact, totals drop to 0, /i & /t show unavailable
        $deletedInvoiceNo = $order1->invoice_no;
        $workflow->softDeleteOrderBySuperAdmin($superAdmin, $order1, 'Duplicate test order', $deletedInvoiceNo);

        $this->assertSoftDeleted('orders', ['id' => $order1->id, 'deleted_by' => $superAdmin->id]);
        $this->assertDatabaseHas('order_items', ['order_id' => $order1->id]);
        $this->assertDatabaseHas('payment_transactions', ['order_id' => $order1->id]);
        $this->assertTrue(ActivityLog::query()->where('action_code', 'ORDER_SOFT_DELETED')->exists());

        $kpisAfterDelete = $analytics->getKpis('today');
        $this->assertSame('0.00', $kpisAfterDelete['total_order_value']);
        $this->assertSame('0.00', $kpisAfterDelete['total_money_collected']);
        $this->assertSame('0.00', $kpisAfterDelete['pending_collection_on_delivery']);

        // Public short links show friendly unavailable page
        $this->get('/i/'.$order1->short_code)->assertStatus(410)->assertSee('This order is no longer available');
        $this->get('/t/'.$order1->short_code)->assertStatus(410)->assertSee('This order is no longer available');

        // Delivery reminders skip BOTH cancelled ($order2) and soft-deleted ($order1)
        ErpNotification::query()->where('entity_type', 'delivery_reminder')->delete();
        $this->artisan('erp:delivery-reminders')->assertExitCode(0);
        $this->assertSame(0, ErpNotification::query()->where('entity_type', 'delivery_reminder')->count());

        // Creating a new order NEVER reuses the deleted invoice number
        $order3 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '15000.00']],
        ]);
        $this->assertNotSame($deletedInvoiceNo, $order3->invoice_no);

        // 5. Super Admin sees Deleted chip in ListOrders and restores $order1
        Livewire::actingAs($superAdmin)
            ->test(ListOrders::class)
            ->call('setStatusChip', 'deleted')
            ->assertSee($deletedInvoiceNo)
            ->assertSee('Duplicate test order')
            ->call('restoreDeletedOrder', $order1->id);

        $this->assertNull($order1->fresh()->deleted_at);
        $this->assertNull($order1->fresh()->deleted_by);
        $this->assertTrue(ActivityLog::query()->where('action_code', 'ORDER_RESTORED')->exists());

        // Both $order1 (restored, 15k) and $order3 (pending approval, 15k) are active => 30,000.00
        $kpisRestored = $analytics->getKpis('today');
        $this->assertSame('30000.00', $kpisRestored['total_order_value']);
        $this->assertSame('5000.00', $kpisRestored['total_money_collected']);
    }

    public function test_users_panel_deactivation_kills_sessions_and_protects_self_and_last_super_admin(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $staff = $this->createUser(UserRole::SalesManager, 'deact.bf@rahima.test', '01777000010', 'Sales Deact');

        // Seed an active session row + remember token for $staff
        $oldRemember = 'old_remember_token_value_1234567890';
        $staff->forceFill(['remember_token' => $oldRemember])->save();
        DB::table('sessions')->insert([
            'id' => 'sess_bf_test_1',
            'user_id' => $staff->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);

        // 1. Deactivating $staff via ListUsers immediately kills sessions & rotates remember_token
        Livewire::actingAs($superAdmin)
            ->test(ListUsers::class)
            ->assertSee('Sales Deact')
            ->call('promptToggleStatus', $staff->id)
            ->assertSet('confirmToggleUserId', $staff->id)
            ->call('confirmToggleStatus');

        $staff->refresh();
        $this->assertSame(UserStatus::Inactive, $staff->status);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $staff->id)->count());
        $this->assertNotSame($oldRemember, $staff->remember_token);

        // 2. Super Admin CANNOT deactivate self
        Livewire::actingAs($superAdmin)
            ->test(ListUsers::class)
            ->call('promptToggleStatus', $superAdmin->id)
            ->assertSet('confirmToggleUserId', null);
        $this->assertSame(UserStatus::Active, $superAdmin->fresh()->status);

        // 3. Last active Super Admin protection: even if another Super Admin exists and is inactive,
        //    the sole active Super Admin cannot be deactivated or demoted via EditUser
        $secondSuper = $this->createUser(UserRole::SuperAdmin, 'super2.bf@rahima.test', '01777000011', 'Second Super');
        $secondSuper->update(['status' => UserStatus::Inactive]);

        // Try to deactivate the sole active super admin ($superAdmin) from another super admin's session
        $secondSuper->update(['status' => UserStatus::Active]);
        // Deactivate $superAdmin first (now $secondSuper is the LAST active super admin)
        Livewire::actingAs($secondSuper)
            ->test(ListUsers::class)
            ->call('promptToggleStatus', $superAdmin->id)
            ->call('confirmToggleStatus');
        $this->assertSame(UserStatus::Inactive, $superAdmin->fresh()->status);

        // Now $secondSuper is the ONLY active super admin -> trying to demote/deactivate via EditUser is blocked
        $this->actingAs($secondSuper);
        Livewire::test(EditUser::class, ['record' => $secondSuper->getRouteKey()])
            ->fillForm(['status' => UserStatus::Inactive->value])
            ->call('save');
        $this->assertSame(UserStatus::Active, $secondSuper->fresh()->status);
    }
}
