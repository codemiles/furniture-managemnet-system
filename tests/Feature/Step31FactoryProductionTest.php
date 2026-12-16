<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Step31FactoryProductionTest extends TestCase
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

    private function createOrder(User $sales, User $showroom, FulfillmentSource $source, bool $approve = true): Order
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'MOD-'.random_int(100, 999),
            'model_name' => 'Factory Dining Table',
            'category' => 'Dining Set',
            'standard_price' => '40000.00',
            'default_wood_type' => 'Segun / Teak',
            'default_polish_color' => 'Teak Gloss',
            'is_active' => true,
        ]);

        if ($source === FulfillmentSource::ShowroomStock) {
            ShowroomStock::query()->create([
                'product_id' => $product->id,
                'available_qty' => 5,
                'display_qty' => 1,
            ]);
        }

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-'.random_int(1000, 9999),
            'full_name' => 'Factory Test Customer',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'street_address' => 'Road 5',
            'area_thana' => 'Dhanmondi',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => $source->value,
            'expected_delivery_date' => now()->addDays(12)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '40000.00'],
            ],
        ]);

        if ($approve) {
            $workflow->verifyPayment($showroom, $order);
            $order = $workflow->approveOrder($showroom, $order);
        }

        return $order;
    }

    public function test_factory_manager_only_sees_approved_factory_orders_and_cannot_access_invoices(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $pendingFactory = $this->createOrder($sales, $showroom, FulfillmentSource::Factory, approve: false);
        $approvedShowroom = $this->createOrder($sales, $showroom, FulfillmentSource::ShowroomStock, approve: true);
        $approvedFactory = $this->createOrder($sales, $showroom, FulfillmentSource::Factory, approve: true);

        $this->assertFalse(Gate::forUser($factory)->allows('view', $pendingFactory));
        $this->assertFalse(Gate::forUser($factory)->allows('view', $approvedShowroom));
        $this->assertTrue(Gate::forUser($factory)->allows('view', $approvedFactory));

        $this->actingAs($factory)->get("/erp/orders/{$pendingFactory->id}")->assertNotFound();
        $this->flushSession();
        $this->actingAs($factory)->get("/erp/orders/{$approvedShowroom->id}")->assertNotFound();
        $this->flushSession();
        $this->actingAs($factory)->get("/erp/orders/{$approvedFactory->id}/invoice")->assertForbidden();

        $approvedFactoryModelCode = $approvedFactory->items()->firstOrFail()->model_code_snapshot;

        $this->actingAs($factory)
            ->get('/erp/orders')
            ->assertOk()
            ->assertSee($approvedFactory->invoice_no)
            ->assertSee($approvedFactoryModelCode)
            ->assertDontSee('Factory Dining Table')
            ->assertSee('Model Name')
            ->assertSee('Karigor Name')
            ->assertDontSee('Cust ID')
            ->assertDontSee($pendingFactory->invoice_no)
            ->assertDontSee($approvedShowroom->invoice_no)
            ->assertDontSee('40,500.00');

        // Single order view short summary hides all financial values from Factory Manager
        $this->actingAs($factory)
            ->get("/erp/orders/{$approvedFactory->id}")
            ->assertOk()
            ->assertSee('Short Summary')
            ->assertDontSee('প্রাইস :')
            ->assertDontSee('ডিসকাউন্ট :')
            ->assertDontSee('টোটাল :')
            ->assertDontSee('এডভান্স :')
            ->assertDontSee('ডেলিভারির পর ডিউ :');
    }

    public function test_factory_production_flow_confirm_and_mark_done_with_raw_photos(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $order = $this->createOrder($sales, $showroom, FulfillmentSource::Factory, approve: true);
        $service = app(OrderWorkflowService::class);

        $factoryNotif = ErpNotification::query()
            ->where('recipient_role', UserRole::FactoryManager->value)
            ->where('entity_type', 'order')
            ->where('entity_id', $order->id)
            ->firstOrFail();

        $this->assertFalse($factoryNotif->is_read);
        $this->assertSame('New Production Order', $factoryNotif->title);

        $this->actingAs($factory)
            ->get('/erp/erp-notifications')
            ->assertOk()
            ->assertSee('New Production Order')
            ->assertDontSee('New Job Sheet')
            ->assertSee('erp-notif-row-unread', false);

        // Showroom cannot start production
        try {
            $service->confirmProduction($showroom, $order, 'Karim Mistri');
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Before Factory Manager understands the job, Start Production is blocked in Policy & UI
        $this->assertTrue(Gate::forUser($factory)->allows('markUnderstood', $order));
        $this->assertFalse(Gate::forUser($factory)->allows('confirmProduction', $order));

        Livewire::actingAs($factory)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('mark_factory_understood')
            ->assertActionHidden('confirm_production')
            ->callAction('mark_factory_understood')
            ->assertHasNoActionErrors()
            ->assertActionHidden('mark_factory_understood')
            ->assertActionVisible('confirm_production');

        $order->refresh();
        $this->assertSame(OrderStatus::OrderApproved, $order->internal_status);
        $this->assertNotNull($order->factory_understood_at);
        $this->assertSame($factory->id, $order->factory_understood_by_id);
        $this->assertSame('Understood (Not Started)', $order->displayStatusLabel());

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'Order Understood',
            'entity_id' => $order->id,
        ]);

        // Factory starts production after understanding the order (no Karigor popup/input)
        Livewire::actingAs($factory)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('confirm_production')
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::InProduction, $order->internal_status);
        $this->assertNull($order->karigor_name);
        $this->assertNotNull($order->production_started_at);

        // Opening ViewOrder / confirming production automatically marks Factory Manager's notification for this order as read
        $factoryNotif->refresh();
        $this->assertTrue($factoryNotif->is_read);
        $this->assertNotNull($factoryNotif->read_at);

        $this->actingAs($factory)
            ->get('/erp/erp-notifications')
            ->assertOk()
            ->assertSee('erp-notif-row-read', false);

        // Marking production done without Quality Check verification is blocked
        try {
            $service->markProductionDone($factory, $order, [], false);
            $this->fail('Expected InvalidArgumentException when Quality Check is not verified.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('quality', strtolower($e->getMessage()));
        }

        // Factory verifies Quality Check and marks production done (no photo upload needed)
        $done = $service->markProductionDone($factory, $order);

        $this->assertSame(OrderStatus::ProductionDone, $done->internal_status);
        $this->assertNotNull($done->production_done_at);
        $this->assertNotNull($done->factory_qc_verified_at);
        $this->assertSame($factory->id, $done->factory_qc_verified_by_id);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'Production Done',
            'entity_id' => $order->id,
        ]);
    }
}
