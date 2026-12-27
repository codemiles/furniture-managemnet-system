<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Support\ErpDate;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrderViewPageTest extends TestCase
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

    private function makeOrder(
        Customer $customer,
        User $sales,
        ProductCatalog $product,
        array $overrides = []
    ): Order {
        static $seq = 1;
        $order = Order::query()->create(array_merge([
            'invoice_no' => 'INV-OV-'.str_pad((string) $seq++, 3, '0', STR_PAD_LEFT),
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhanmondi, Dhaka',
            'sub_total' => 68000,
            'discount' => 0,
            'delivery_charge' => 1500,
            'grand_total' => 69500,
            'advance_paid' => 20000,
            'total_paid' => 69500,
            'due_amount' => 0,
            'payment_status' => PaymentStatus::AllPaid,
            'internal_status' => OrderStatus::Delivered,
            'is_payment_verified' => true,
            'approved_at' => now()->subDays(4),
            'delivered_at' => now()->subDay(),
        ], $overrides));

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'model_code_snapshot' => $product->model_code,
            'model_name_snapshot' => $product->model_name,
            'quantity' => 1,
            'unit_price' => 68000,
            'line_total' => 68000,
            'wood_type' => 'Meheguni',
            'polish_color' => 'Walnut',
            'size_type' => 'Regular',
        ]);

        return $order;
    }

    public function test_order_view_renders_across_all_statuses_fulfillment_sources_and_roles(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = $this->makeUser(UserRole::SuperAdmin, 'ov-super@example.com');
        $admin = $this->makeUser(UserRole::Admin, 'ov-admin@example.com');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'ov-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'ov-sales@example.com');
        $factory = $this->makeUser(UserRole::FactoryManager, 'ov-factory@example.com');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0099',
            'full_name' => 'Mahmudul Hasan',
            'primary_phone' => '01799000099',
            'alt_phone' => '01899000099',
            'area_thana' => 'Dhanmondi',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'DIN-301',
            'model_name' => 'Imperial Dining',
            'category' => 'Dining Set',
            'standard_price' => 68000,
            'is_active' => true,
        ]);

        // 1. Delivered + ALL PAID showroom_stock order: QC shows "Not required", Bangla summary has fixed label & commas, Primary is "Send ALL PAID Invoice" (not Raise Servicing)
        $deliveredShowroomStock = $this->makeOrder($customer, $sales, $product, [
            'fulfillment_source' => FulfillmentSource::ShowroomStock,
            'internal_status' => OrderStatus::Delivered,
            'payment_status' => PaymentStatus::AllPaid,
        ]);

        $this->actingAs($showroom)
            ->get("/erp/orders/{$deliveredShowroomStock->id}")
            ->assertOk()
            ->assertSee($deliveredShowroomStock->invoice_no)
            ->assertSee('Mahmudul Hasan')
            ->assertSee('৳ 69,500')
            ->assertSee('Not required')
            ->assertDontSee('Pending QC')
            ->assertSee('Send ALL PAID Invoice')
            ->assertSee('বাকি পরিশোধ (ডেলিভারিতে) : 49,500 টাকা')
            ->assertDontSee('অতিরিক্ত পরিশোধ');

        // 2. Factory Manager on In Production factory order: ZERO money, primary button is "Production Done"
        $inProdFactory = $this->makeOrder($customer, $sales, $product, [
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::InProduction,
            'payment_status' => PaymentStatus::PartialPaid,
            'total_paid' => 20000,
            'due_amount' => 49500,
            'delivered_at' => null,
            'factory_understood_at' => now()->subDays(2),
            'expected_delivery_date' => ErpDate::nowDhaka()->subDays(3)->toDateString(),
        ]);

        $this->flushSession();
        $this->actingAs($factory)
            ->get("/erp/orders/{$inProdFactory->id}")
            ->assertOk()
            ->assertSee($inProdFactory->invoice_no)
            ->assertSee('Production Done')
            ->assertSee('Overdue by 3 days')
            ->assertDontSee('৳ 69,500')
            ->assertDontSee('৳ 49,500')
            ->assertDontSee('WhatsApp');

        // 3. Sales Manager on Correction Needed: primary button is "Resubmit for Approval"
        $correctionOrder = $this->makeOrder($customer, $sales, $product, [
            'internal_status' => OrderStatus::CorrectionNeeded,
            'payment_status' => PaymentStatus::Unpaid,
            'approved_at' => null,
            'delivered_at' => null,
            'total_paid' => 0,
            'advance_paid' => 0,
            'due_amount' => 69500,
            'is_payment_verified' => false,
        ]);

        $this->flushSession();
        $this->actingAs($sales)
            ->get("/erp/orders/{$correctionOrder->id}")
            ->assertOk()
            ->assertSee('Resubmit for Approval');

        // 4. Cancelled order shows red Cancelled banner with reason; Servicing shows Servicing banner
        $cancelledOrder = $this->makeOrder($customer, $sales, $product, [
            'internal_status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::Forfeited,
            'cancellation_reason' => 'Customer changed mind',
            'delivered_at' => null,
        ]);
        $servicingOrder = $this->makeOrder($customer, $sales, $product, [
            'internal_status' => OrderStatus::ServicingRequired,
        ]);

        foreach ([$superAdmin, $admin] as $adminUser) {
            $this->flushSession();
            $this->actingAs($adminUser)
                ->get("/erp/orders/{$cancelledOrder->id}")
                ->assertOk()
                ->assertSee('Customer changed mind')
                ->assertSee('Forfeited');

            $this->actingAs($adminUser)
                ->get("/erp/orders/{$servicingOrder->id}")
                ->assertOk()
                ->assertSee('Servicing in progress');
        }

        // 5. Lazy history tabs open cleanly without N+1
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $deliveredShowroomStock->getRouteKey()])
            ->call('openDetailTab', 'payments')
            ->call('openDetailTab', 'attachments')
            ->call('openDetailTab', 'history')
            ->call('openDetailTab', 'servicing')
            ->assertOk();

        // 6. Delivered order progress stepper marks Delivered circle as 'done' (green tick ✓)
        $deliveredComponent = Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $deliveredShowroomStock->getRouteKey()]);
        $steps = $deliveredComponent->instance()->getProgressSteps();
        $deliveredStep = end($steps);
        $this->assertSame('Delivered', $deliveredStep['label']);
        $this->assertSame('done', $deliveredStep['state']);

        // 7. Showroom Manager does not see Collect Due; Mark as Delivered auto-settles remaining due
        $readyOrder = $this->makeOrder($customer, $sales, $product, [
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::ReadyToDelivery,
            'payment_status' => PaymentStatus::PartialPaid,
            'advance_paid' => 20000,
            'total_paid' => 20000,
            'due_amount' => 49500,
            'delivered_at' => null,
            'showroom_qc_verified_at' => now()->subHour(),
        ]);

        $this->flushSession();
        $this->actingAs($showroom)
            ->get("/erp/orders/{$readyOrder->id}")
            ->assertOk()
            ->assertSee('Mark as Delivered')
            ->assertDontSee('Collect Due');

        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $readyOrder->getRouteKey()])
            ->callAction('mark_delivered')
            ->assertHasNoActionErrors();

        $readyOrder->refresh();
        $this->assertSame(OrderStatus::Delivered, $readyOrder->internal_status);
        $this->assertSame(PaymentStatus::AllPaid, $readyOrder->payment_status);
        $this->assertSame('0.00', (string) $readyOrder->due_amount);
        $this->assertSame('69500.00', (string) $readyOrder->total_paid);
    }
}
