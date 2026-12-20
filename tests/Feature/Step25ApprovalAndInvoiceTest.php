<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\ErpNotificationResource\Pages\ListErpNotifications;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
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

class Step25ApprovalAndInvoiceTest extends TestCase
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

    private function createSampleOrder(User $sales, FulfillmentSource $source = FulfillmentSource::Factory, string $advance = '5000.00'): array
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'BED-'.random_int(100, 999),
            'model_name' => 'King Size Segun Bed',
            'category' => 'Bed',
            'standard_price' => '55000.00',
            'default_wood_type' => 'Segun / Teak',
            'default_polish_color' => 'Teak Gloss',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-'.random_int(1000, 9999),
            'full_name' => 'Mahmudul Hasan',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'street_address' => 'Road 9, Sector 7',
            'area_thana' => 'Uttara',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => $source->value,
            'expected_delivery_date' => now()->addDays(15)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '1200.00',
            'advance_paid' => $advance,
            'advance_payment_method' => bccomp($advance, '0.00', 2) > 0 ? PaymentMethod::Bank->value : null,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '55000.00'],
            ],
        ]);

        return [$order, $product, $customer];
    }

    public function test_approval_is_blocked_when_advance_is_unverified_and_only_showroom_can_approve(): void
    {
        Storage::fake('local');

        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        [$order] = $this->createSampleOrder($sales, FulfillmentSource::Factory, '5000.00');
        $service = app(OrderWorkflowService::class);

        $this->assertFalse(Gate::forUser($sales)->allows('approve', $order));
        $this->assertFalse(Gate::forUser($admin)->allows('approve', $order));
        $this->assertTrue(Gate::forUser($showroom)->allows('approve', $order));

        // Non-showroom role blocked on server side
        try {
            $service->approveOrder($admin, $order);
            $this->fail('Expected AuthorizationException for Super Admin.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Showroom blocked until payment is verified
        try {
            $service->approveOrder($showroom, $order);
            $this->fail('Expected approval to be blocked without payment verification.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('verified', strtolower($e->getMessage()));
        }

        $order->refresh();
        $this->assertSame(OrderStatus::PendingApproval, $order->internal_status);
        $this->assertNull($order->approved_at);

        // Verify payment then approve via Filament ViewOrder
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('verify_payment')
            ->assertHasNoActionErrors()
            ->callAction('approve_order')
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertTrue($order->is_payment_verified);
        $this->assertSame(OrderStatus::OrderApproved, $order->internal_status);
        $this->assertNotNull($order->approved_at);

        // Sales edits & deletes are now locked
        $this->assertFalse(Gate::forUser($sales)->allows('update', $order));
        $this->assertFalse(Gate::forUser($sales)->allows('delete', $order));
        $this->actingAs($sales)->get("/erp/orders/{$order->id}/edit")->assertForbidden();

        // Factory notified & Invoice PDF generated in private storage
        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::FactoryManager->value,
            'entity_id' => $order->id,
        ]);

        $invoiceAttachment = $order->latestInvoiceAttachment();
        $this->assertNotNull($invoiceAttachment);
        $this->assertSame(AttachmentType::InvoicePdf, $invoiceAttachment->attachment_type);
        Storage::disk('local')->assertExists($invoiceAttachment->file_url);

        // Authorized staff can download invoice PDF
        $this->actingAs($showroom)
            ->get(route('erp.orders.invoice', $order))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_showroom_stock_approval_blocks_insufficient_stock_and_fast_tracks_when_available(): void
    {
        Storage::fake('local');

        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        // Advance = 0 so payment verification is not required
        [$order, $product] = $this->createSampleOrder($sales, FulfillmentSource::ShowroomStock, '0.00');
        $service = app(OrderWorkflowService::class);

        // Insufficient stock (no stock row -> 0 available, 2 needed)
        try {
            $service->approveOrder($showroom, $order);
            $this->fail('Expected insufficient stock exception.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Insufficient showroom stock', $e->getMessage());
        }

        $order->refresh();
        $this->assertSame(OrderStatus::PendingApproval, $order->internal_status);

        // Seed 5 units in showroom_stock
        $stock = ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 5,
            'display_qty' => 1,
        ]);

        $approved = $service->approveOrder($showroom, $order);

        $this->assertSame(OrderStatus::ReadyToDelivery, $approved->internal_status);
        $this->assertNotNull($approved->approved_at);

        $stock->refresh();
        $this->assertSame(3, $stock->available_qty);

        $this->assertDatabaseHas('stock_movements', [
            'item_type' => 'showroom_product',
            'item_id' => $product->id,
            'movement_type' => StockMovementType::ShowroomSaleOut->value,
            'quantity' => '2.00',
            'reference_id' => $order->id,
        ]);

        // WhatsApp dispatch recording & link
        $service->markWhatsappSent($showroom, $approved);
        $approved->refresh();
        $this->assertNotNull($approved->whatsapp_sent_at);

        $waUrl = $service->buildWhatsappInvoiceUrl($approved);
        $this->assertStringContainsString('https://wa.me/8801', $waUrl);
        $this->assertStringContainsString(rawurlencode('/i/'.$approved->short_code), $waUrl);
        $this->assertStringContainsString(rawurlencode('/t/'.$approved->short_code), $waUrl);
    }

    public function test_showroom_manager_direct_order_is_immediately_approved_with_invoice_and_stock_handling(): void
    {
        Storage::fake('local');

        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'BED-901',
            'model_name' => 'Showroom Direct King Bed',
            'category' => 'Bed',
            'standard_price' => '45000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0088',
            'full_name' => 'Naimur Rahman',
            'primary_phone' => '01755443322',
            'created_by_id' => $showroom->id,
        ]);

        // 1. Direct Factory Order via Livewire CreateOrder -> immediately OrderApproved + payment verified + Invoice PDF
        Livewire::actingAs($showroom)
            ->test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(10)->toDateString(),
                'delivery_location' => 'Uttara Sector 11, Dhaka',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 1,
                        'unit_price' => '45000.00',
                        'wood_type' => 'Shegun',
                        'polish_color' => 'Natural',
                        'size_type' => 'Regular',
                    ],
                ],
                'discount' => '0.00',
                'delivery_charge' => '1000.00',
                'advance_paid' => '15000.00',
                'advance_payment_method' => PaymentMethod::Cash->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $factoryOrder = Order::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame(OrderStatus::OrderApproved, $factoryOrder->internal_status);
        $this->assertNotNull($factoryOrder->approved_at);
        $this->assertSame($showroom->id, $factoryOrder->showroom_manager_id);
        $this->assertTrue($factoryOrder->is_payment_verified);
        $this->assertNotNull($factoryOrder->latestInvoiceAttachment());
        Storage::disk('local')->assertExists($factoryOrder->latestInvoiceAttachment()->file_url);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::FactoryManager->value,
            'entity_id' => $factoryOrder->id,
        ]);

        // 2. Direct Showroom Stock Order blocked cleanly when stock is insufficient
        Livewire::actingAs($showroom)
            ->test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'delivery_location' => 'Uttara Sector 11, Dhaka',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 2,
                        'unit_price' => '45000.00',
                    ],
                ],
                'discount' => '0.00',
                'delivery_charge' => '0.00',
                'advance_paid' => '0.00',
            ])
            ->call('create')
            ->assertNotified('Cannot Create Order');

        $this->assertSame(1, Order::query()->count());

        // 3. Direct Showroom Stock Order succeeds & fast-tracks to ReadyToDelivery when stock exists
        $stock = ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 4,
            'display_qty' => 1,
        ]);

        Livewire::actingAs($showroom)
            ->test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'delivery_location' => 'Uttara Sector 11, Dhaka',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 2,
                        'unit_price' => '45000.00',
                    ],
                ],
                'discount' => '0.00',
                'delivery_charge' => '0.00',
                'advance_paid' => '20000.00',
                'advance_payment_method' => PaymentMethod::Bkash->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $stockOrder = Order::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(OrderStatus::ReadyToDelivery, $stockOrder->internal_status);
        $this->assertTrue($stockOrder->is_payment_verified);
        $this->assertNotNull($stockOrder->latestInvoiceAttachment());
        $stock->refresh();
        $this->assertSame(2, $stock->available_qty);
    }

    public function test_showroom_manager_can_open_order_directly_from_notifications(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        [$order] = $this->createSampleOrder($sales, FulfillmentSource::Factory, '5000.00');

        $notification = ErpNotification::query()
            ->where('recipient_role', UserRole::ShowroomManager->value)
            ->where('entity_type', 'order')
            ->where('entity_id', $order->id)
            ->firstOrFail();

        $this->assertFalse($notification->is_read);

        Livewire::actingAs($showroom)
            ->test(ListErpNotifications::class)
            ->assertCanSeeTableRecords([$notification])
            ->callTableAction('open_target', $notification)
            ->assertRedirect(OrderResource::getUrl('view', ['record' => $order]));

        $notification->refresh();
        $this->assertTrue($notification->is_read);
        $this->assertNotNull($notification->read_at);

        // Showroom Manager sees inline Approve Order & Verify Payment buttons beside Copy Summary
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Copy Summary')
            ->assertSee("replaceMountedAction('approve_order')", false)
            ->assertSee("replaceMountedAction('verify_payment')", false);

        // Sales Manager does NOT see Approve Order button in Short Summary
        Livewire::actingAs($sales)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Copy Summary')
            ->assertDontSee("replaceMountedAction('approve_order')", false);
    }
}
