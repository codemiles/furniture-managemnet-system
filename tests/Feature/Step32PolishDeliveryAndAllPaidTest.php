<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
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

class Step32PolishDeliveryAndAllPaidTest extends TestCase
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

    private function createFactoryOrderInProductionDone(User $sales, User $showroom, User $factory): Order
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'SOFA-'.random_int(100, 999),
            'model_name' => 'Velvet Sofa Set',
            'category' => 'Sofa',
            'standard_price' => '50000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-'.random_int(1000, 9999),
            'full_name' => 'Sadia Rahman',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'street_address' => 'House 3, Road 8',
            'area_thana' => 'Gulshan',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '1000.00',
            'advance_paid' => '15000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '50000.00'],
            ],
        ]);

        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $order = $workflow->confirmProduction($factory, $order, 'Kamal Mistri');

        return $workflow->markProductionDone($factory, $order, ['order-attachments/raw1.jpg']);
    }

    public function test_polish_ready_and_delivery_settles_due_and_generates_all_paid_invoice(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $order = $this->createFactoryOrderInProductionDone($sales, $showroom, $factory);
        $workflow = app(OrderWorkflowService::class);

        // Non-showroom blocked from starting polish
        try {
            $workflow->startPolish($factory, $order);
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $order = $workflow->startPolish($showroom, $order);
        $this->assertSame(OrderStatus::PolishRunning, $order->internal_status);

        $order = $workflow->verifyShowroomQualityCheck($showroom, $order);
        $this->assertNotNull($order->showroom_qc_verified_at);

        $order = $workflow->markReadyToDelivery($showroom, $order);
        $this->assertSame(OrderStatus::ReadyToDelivery, $order->internal_status);

        // Delivery blocked if remaining due > 0 and checkbox not confirmed
        try {
            $workflow->markDelivered($showroom, $order, [
                'delivery_method' => DeliveryMethod::CompanyVan->value,
                'due_payment_method' => PaymentMethod::Cash->value,
                'full_due_confirmed' => false,
            ]);
            $this->fail('Expected InvalidArgumentException when full due not confirmed.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('36000.00', $e->getMessage());
        }

        // Confirm delivery with full due collection
        $delivered = $workflow->markDelivered($showroom, $order, [
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'driver_name' => 'Alamgir',
            'driver_phone' => '01812345678',
            'vehicle_no' => 'DHAKA-METRO-1122',
            'due_payment_method' => PaymentMethod::Bank->value,
            'full_due_confirmed' => true,
        ]);

        $this->assertSame(OrderStatus::Delivered, $delivered->internal_status);
        $this->assertSame('51000.00', $delivered->total_paid);
        $this->assertSame('0.00', $delivered->due_amount);
        $this->assertSame(PaymentStatus::AllPaid, $delivered->payment_status);
        $this->assertNotNull($delivered->delivered_at);
        $this->assertNotNull($delivered->all_paid_invoice_generated_at);

        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $order->id,
            'transaction_type' => TransactionType::DueCollection->value,
            'amount' => '36000.00',
            'payment_method' => PaymentMethod::Bank->value,
        ]);

        $this->assertDatabaseHas('delivery_records', [
            'order_id' => $order->id,
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'due_collected_on_delivery' => '36000.00',
            'due_payment_method' => PaymentMethod::Bank->value,
        ]);

        $latestInvoice = $delivered->latestInvoiceAttachment();
        $this->assertNotNull($latestInvoice);
        $this->assertSame(AttachmentType::AllPaidInvoicePdf, $latestInvoice->attachment_type);
        $this->assertSame("{$delivered->invoice_no}-PAID", $latestInvoice->caption);
        Storage::disk('local')->assertExists($latestInvoice->file_url);

        // Tier 2 public tracking shows ALL PAID and latest PAID invoice
        $this->get('/track-order?t='.$delivered->tracking_token)
            ->assertOk()
            ->assertSee('ALL PAID')
            ->assertSee('Delivered');
    }

    public function test_pre_delivery_due_collection_generates_all_paid_invoice_and_delivery_skips_payment_when_zero_due(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'CHR-101',
            'model_name' => 'Showroom Accent Chair',
            'category' => 'Chair',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 4,
            'display_qty' => 1,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-2001',
            'full_name' => 'Tanvir Ahmed',
            'primary_phone' => '01755556666',
            'street_address' => 'Road 2',
            'area_thana' => 'Mirpur',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '2000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '12000.00'],
            ],
        ]);

        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order); // ReadyToDelivery directly

        // Partial pre-delivery collection (BDT 4,000)
        $order = $workflow->collectPreDeliveryDue($showroom, $order, '4000.00', PaymentMethod::Nagad, 'NG-111');
        $this->assertSame('6000.00', $order->total_paid);
        $this->assertSame('6000.00', $order->due_amount);
        $this->assertSame(PaymentStatus::PartialPaid, $order->payment_status);
        $this->assertNull($order->all_paid_invoice_generated_at);

        // Final pre-delivery collection (BDT 6,000) -> triggers ALL PAID invoice automatically
        $order = $workflow->collectPreDeliveryDue($showroom, $order, '6000.00', PaymentMethod::Bkash, 'BK-222');
        $this->assertSame('12000.00', $order->total_paid);
        $this->assertSame('0.00', $order->due_amount);
        $this->assertSame(PaymentStatus::AllPaid, $order->payment_status);
        $this->assertNotNull($order->all_paid_invoice_generated_at);
        $this->assertSame(AttachmentType::AllPaidInvoicePdf, $order->latestInvoiceAttachment()?->attachment_type);

        // Delivery with 0 due -> handover details only
        $delivered = $workflow->markDelivered($showroom, $order, [
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
            'receiver_name' => 'Tanvir Ahmed',
            'receiver_phone' => '01755556666',
        ]);

        $this->assertSame(OrderStatus::Delivered, $delivered->internal_status);
        $this->assertDatabaseHas('delivery_records', [
            'order_id' => $order->id,
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
            'due_collected_on_delivery' => '0.00',
            'due_payment_method' => 'none',
        ]);
    }
}
