<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StockMovementType;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class Step33CancelEditAndServicingTest extends TestCase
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

    private function setupOrder(
        User $sales,
        FulfillmentSource $source = FulfillmentSource::Factory,
        string $price = '30000.00',
        string $advance = '5000.00',
    ): array {
        $product = ProductCatalog::query()->create([
            'model_code' => 'MOD-'.random_int(100, 999),
            'model_name' => 'Custom Wardrobe',
            'category' => 'Wardrobe',
            'standard_price' => $price,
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
            'full_name' => 'Test Client',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'street_address' => 'Road 10',
            'area_thana' => 'Uttara',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => $source->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => $advance,
            'advance_payment_method' => bccomp($advance, '0.00', 2) > 0 ? PaymentMethod::Cash->value : null,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => $price],
            ],
        ]);

        return [$order, $product];
    }

    public function test_cancellation_unverified_advance_yes_and_no_money_rules(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $workflow = app(OrderWorkflowService::class);

        // Case 1: Unverified advance, answer = NO -> clear advance, keep audit row with note, NO forfeit
        [$orderNo] = $this->setupOrder($sales, FulfillmentSource::Factory, '20000.00', '4000.00');

        try {
            $workflow->cancelOrder($showroom, $orderNo, 'Customer changed mind', null);
            $this->fail('Expected prompt validation when unverified advance > 0.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('receive', strtolower($e->getMessage()));
        }

        $cancelledNo = $workflow->cancelOrder($admin, $orderNo, 'Fake entry', false);
        $this->assertSame(OrderStatus::Cancelled, $cancelledNo->internal_status);
        $this->assertSame('0.00', $cancelledNo->advance_paid);
        $this->assertSame('0.00', $cancelledNo->total_paid);
        $this->assertFalse($cancelledNo->is_payment_verified);
        $this->assertSame(PaymentStatus::Unpaid, $cancelledNo->payment_status);

        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $orderNo->id,
            'transaction_type' => TransactionType::Advance->value,
            'reference_note' => 'Not received (cancelled)',
        ]);
        $this->assertDatabaseMissing('payment_transactions', [
            'order_id' => $orderNo->id,
            'transaction_type' => TransactionType::Forfeit->value,
        ]);

        // Case 2: Unverified advance, answer = YES -> verified = true, forfeit marker logged, status = forfeited
        [$orderYes] = $this->setupOrder($sales, FulfillmentSource::Factory, '20000.00', '6000.00');
        $cancelledYes = $workflow->cancelOrder($showroom, $orderYes, 'Customer cancelled', true);

        $this->assertTrue($cancelledYes->is_payment_verified);
        $this->assertSame('6000.00', $cancelledYes->total_paid);
        $this->assertSame(PaymentStatus::Forfeited, $cancelledYes->payment_status);
        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $orderYes->id,
            'transaction_type' => TransactionType::Forfeit->value,
            'amount' => '6000.00',
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::SuperAdmin->value,
            'entity_id' => $orderYes->id,
        ]);
    }

    public function test_cancellation_restores_showroom_stock_and_triggers_factory_stop_work(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);
        $workflow = app(OrderWorkflowService::class);

        // Showroom-stock order approved (deducts 2 from 5 -> 3), then cancelled -> restores 2 -> 5
        [$srOrder, $srProduct] = $this->setupOrder($sales, FulfillmentSource::ShowroomStock, '10000.00', '5000.00');
        $workflow->verifyPayment($showroom, $srOrder);
        $srOrder = $workflow->approveOrder($showroom, $srOrder);
        $this->assertSame(3, ShowroomStock::where('product_id', $srProduct->id)->value('available_qty'));

        $workflow->cancelOrder($showroom, $srOrder, 'Customer switched model');
        $this->assertSame(5, ShowroomStock::where('product_id', $srProduct->id)->value('available_qty'));
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $srProduct->id,
            'movement_type' => StockMovementType::ShowroomIn->value,
            'quantity' => '2.00',
        ]);

        // Factory order cancelled while In Production -> Stop-Work Alert visible until acknowledged
        [$facOrder] = $this->setupOrder($sales, FulfillmentSource::Factory, '15000.00', '5000.00');
        $workflow->verifyPayment($showroom, $facOrder);
        $facOrder = $workflow->approveOrder($showroom, $facOrder);
        $facOrder = $workflow->confirmProduction($factory, $facOrder, 'Karigor 1');

        $workflow->cancelOrder($showroom, $facOrder, 'Emergency cancel');

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::FactoryManager->value,
            'title' => "STOP-WORK ALERT: {$facOrder->invoice_no}",
        ]);

        $this->actingAs($factory)
            ->get('/erp/orders?activeTab=cancelled')
            ->assertOk()
            ->assertSee($facOrder->invoice_no);

        $workflow->acknowledgeFactoryAlert($factory, $facOrder->fresh());
        $this->assertNotNull($facOrder->fresh()->stop_work_acknowledged_at);
    }

    public function test_edit_approved_order_enforces_payment_floor_recalculates_status_and_generates_revised_invoice(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $workflow = app(OrderWorkflowService::class);

        // Create factory order paid 100% in advance (60,000) -> all_paid
        [$order, $product] = $this->setupOrder($sales, FulfillmentSource::Factory, '30000.00', '60000.00');
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $this->assertSame(PaymentStatus::AllPaid, $order->payment_status);

        // Non-showroom/non-super-admin (e.g. Sales Executive) blocked from editing approved orders
        try {
            $workflow->editApprovedOrder($sales, $order, [
                'change_reason' => 'Test',
                'expected_delivery_date' => now()->addDays(20)->toDateString(),
            ]);
            $this->fail('Expected AuthorizationException for Sales Executive.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Payment floor rule blocks lowering grand_total below 60,000
        try {
            $workflow->editApprovedOrder($showroom, $order, [
                'change_reason' => 'Reduce quantity to 1',
                'expected_delivery_date' => now()->addDays(20)->toDateString(),
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '30000.00'],
                ],
            ]);
            $this->fail('Expected payment floor block.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('60000.00', $e->getMessage());
        }

        // Increase grand_total to 70,000 -> revision R1, due = 10,000, status reverts from all_paid to partial_paid
        $edited = $workflow->editApprovedOrder($showroom, $order, [
            'change_reason' => 'Added premium carving and extra polish',
            'expected_delivery_date' => now()->addDays(20)->toDateString(),
            'delivery_charge' => '2000.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '34000.00'],
            ],
        ]);

        $this->assertSame(1, $edited->revision_no);
        $this->assertSame('70000.00', $edited->grand_total);
        $this->assertSame('10000.00', $edited->due_amount);
        $this->assertSame(PaymentStatus::PartialPaid, $edited->payment_status);

        $latest = $edited->latestInvoiceAttachment();
        $this->assertSame(AttachmentType::RevisedInvoicePdf, $latest?->attachment_type);
        $this->assertSame("{$edited->invoice_no}-R1", $latest?->caption);
        $this->assertDatabaseHas('order_change_requests', [
            'order_id' => $order->id,
            'price_delta' => '10000.00',
        ]);
    }

    public function test_servicing_ticket_reverts_order_to_delivered_on_completion(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $workflow = app(OrderWorkflowService::class);

        [$order] = $this->setupOrder($sales, FulfillmentSource::ShowroomStock, '10000.00', '20000.00');
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $delivered = $workflow->markDelivered($showroom, $order, [
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
        ]);

        $originalDeliveredAt = $delivered->delivered_at->toIso8601String();

        $servicing = $workflow->openServicingTicket($showroom, $delivered, [
            'issue_details' => 'Minor scratch on side panel during transport.',
            'servicing_cost' => '750.00',
            'notify_factory' => true,
        ]);

        $this->assertSame(OrderStatus::ServicingRequired, $servicing->internal_status);
        $this->assertSame($originalDeliveredAt, $servicing->delivered_at->toIso8601String());
        $this->assertDatabaseHas('servicing_tickets', [
            'order_id' => $order->id,
            'servicing_cost' => '750.00',
            'status' => 'required',
        ]);

        // Public tracker masks ServicingRequired as Servicing In Progress
        $this->get('/track-order?q='.$order->invoice_no)->assertSee('Servicing In Progress');

        // Completing servicing auto-reverts status to Delivered
        $reverted = $workflow->completeServicingTicket($showroom, $servicing, 'Touched up polish.');
        $this->assertSame(OrderStatus::Delivered, $reverted->internal_status);
        $this->assertDatabaseHas('servicing_tickets', [
            'order_id' => $order->id,
            'status' => 'done',
        ]);
    }
}
