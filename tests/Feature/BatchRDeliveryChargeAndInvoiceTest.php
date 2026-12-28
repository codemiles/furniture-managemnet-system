<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Models\WhatsappLog;
use App\Services\AnalyticsService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class BatchRDeliveryChargeAndInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role, string $name): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $name,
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

    public function test_delivery_charge_editable_after_approval_by_super_admin_and_showroom_only_with_all_rules(): void
    {
        Storage::fake('local');

        $superAdmin = $this->createStaff(UserRole::SuperAdmin, 'Super Admin R');
        $admin = $this->createStaff(UserRole::Admin, 'Admin R');
        $showroom = $this->createStaff(UserRole::ShowroomManager, 'Showroom R');
        $sales = $this->createStaff(UserRole::SalesManager, 'Sales R');
        $factory = $this->createStaff(UserRole::FactoryManager, 'Factory R');

        $product = ProductCatalog::query()->create([
            'model_code' => 'SOFA-R1',
            'model_name' => 'Batch R Sofa',
            'category' => 'Sofa',
            'standard_price' => '20000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 10,
            'display_qty' => 1,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-R001',
            'full_name' => 'Delivery Test Client',
            'primary_phone' => '01722334455',
            'street_address' => 'Road 5',
            'area_thana' => 'Uttara',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $analytics = app(AnalyticsService::class);

        // Create approved factory order (20,000, delivery not decided, advance 5,000 verified -> due 15,000)
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_charge' => null,
            'is_free_delivery' => false,
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $originalInvoiceNo = $order->invoice_no;

        // Move into production to prove delivery charge edit does NOT reset approval or production step
        $order->update(['internal_status' => OrderStatus::InProduction]);

        // 1. Disallowed roles (Admin, SalesManager, FactoryManager) are blocked on the server
        foreach ([$admin, $sales, $factory] as $unauthorized) {
            try {
                $workflow->updateApprovedDeliveryCharge($unauthorized, $order, '1500', false, 'Attempt');
                $this->fail("{$unauthorized->role->value} must NOT be allowed to edit delivery charge after approval.");
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        // Log a WhatsApp send BEFORE the delivery change to verify the resend prompt appears after update
        WhatsappLog::query()->create([
            'order_id' => $order->id,
            'user_id' => $showroom->id,
            'message_type' => 'order_confirmed',
            'phone' => $customer->primary_phone,
            'opened_at' => now()->subMinute(),
        ]);

        $initialPdfId = $order->latestInvoiceAttachment()?->id;

        // 2. Showroom Manager sets a delivery charge of 1,500
        $order = $workflow->updateApprovedDeliveryCharge($showroom, $order, '1500', false, 'Agreed van fare');

        $this->assertSame($originalInvoiceNo, $order->invoice_no);
        $this->assertSame(OrderStatus::InProduction, $order->internal_status);
        $this->assertSame('1500.00', (string) $order->delivery_charge);
        $this->assertFalse((bool) $order->is_free_delivery);
        $this->assertSame('21500.00', (string) $order->grand_total);
        $this->assertSame('16500.00', (string) $order->due_amount);
        $this->assertSame(PaymentStatus::PartialPaid, $order->payment_status);

        // Fresh RevisedInvoicePdf generated (never stale cached PDF)
        $latestPdf = $order->latestInvoiceAttachment();
        $this->assertNotNull($latestPdf);
        $this->assertNotSame($initialPdfId, $latestPdf->id);
        $this->assertSame(AttachmentType::RevisedInvoicePdf, $latestPdf->attachment_type);

        // Order history saved + salesperson notified + Dashboard totals immediately updated
        $this->assertTrue(
            $order->statusHistory->contains(fn ($h): bool => str_contains((string) $h->remarks, 'Delivery charge updated: Not decided yet ->')
                && str_contains((string) $h->remarks, '1,500')
                && str_contains((string) $h->remarks, '(Agreed van fare)'))
        );
        $this->assertTrue(
            ErpNotification::query()
                ->where('recipient_user_id', $sales->id)
                ->where('title', 'Delivery charge updated')
                ->where('entity_id', $order->id)
                ->exists()
        );
        $this->assertSame('21500.00', $analytics->getKpis('this_month')['total_order_value']);
        $this->assertSame('16500.00', $analytics->getKpis('this_month')['pending_collection_on_delivery']);

        // Order View shows WhatsApp resend notice after delivery change
        $this->actingAs($showroom)
            ->get("/erp/orders/{$order->id}")
            ->assertOk()
            ->assertSee('Set delivery charge')
            ->assertSee('Delivery charge changed. Send the updated invoice');

        // 3. Super Admin sets it to Free, then back to Not decided (0)
        $order = $workflow->updateApprovedDeliveryCharge($superAdmin, $order, null, true, 'Free promo');
        $this->assertSame('0.00', (string) $order->delivery_charge);
        $this->assertTrue((bool) $order->is_free_delivery);
        $this->assertSame('Free', $order->deliveryChargeLabel(false));
        $this->assertSame('20000.00', (string) $order->grand_total);
        $this->assertSame('15000.00', (string) $order->due_amount);

        $order = $workflow->updateApprovedDeliveryCharge($superAdmin, $order, '00', false, 'Reset pending');
        $this->assertSame('0.00', (string) $order->delivery_charge);
        $this->assertFalse((bool) $order->is_free_delivery);
        $this->assertSame('Not decided yet', $order->deliveryChargeLabel(false));

        // 4. Fully paid order: adding a delivery charge makes it PartialPaid (due again),
        //    and reducing total below already-paid amount is BLOCKED!
        $order = $workflow->collectPreDeliveryDue($showroom, $order, '15000.00', PaymentMethod::Cash->value, 'Paid full 20k');
        $this->assertSame(PaymentStatus::AllPaid, $order->payment_status);
        $this->assertSame('0.00', (string) $order->due_amount);

        // Add 1,000 delivery charge -> now 21,000 total, 1,000 due, PartialPaid!
        $order = $workflow->updateApprovedDeliveryCharge($showroom, $order, '1000', false, 'Added van fare');
        $this->assertSame('21000.00', (string) $order->grand_total);
        $this->assertSame('1000.00', (string) $order->due_amount);
        $this->assertSame(PaymentStatus::PartialPaid, $order->payment_status);
        $this->assertNull($order->all_paid_invoice_generated_at);

        // Pay the remaining 1,000 so total_paid = 21,000, then try to set Free (total 20,000 < 21,000 paid) -> BLOCKED!
        $order = $workflow->collectPreDeliveryDue($showroom, $order, '1000.00', PaymentMethod::Cash->value, 'Paid delivery');
        $this->assertSame('21000.00', (string) $order->total_paid);
        try {
            $workflow->updateApprovedDeliveryCharge($superAdmin, $order, null, true, 'Too low');
            $this->fail('Reducing grand total below total_paid must be blocked.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('lower than the amount already paid', $e->getMessage());
        }

        // 5. Delivered, Cancelled, and Soft-Deleted orders are ALL blocked
        $order->update(['internal_status' => OrderStatus::ReadyToDelivery]);
        $deliveredOrder = $workflow->markDelivered($showroom, $order, [
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'due_payment_method' => PaymentMethod::Cash->value,
            'full_due_confirmed' => true,
        ]);
        try {
            $workflow->updateApprovedDeliveryCharge($superAdmin, $deliveredOrder, '500', false);
            $this->fail('Delivered order must be blocked.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $cancelOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);
        $workflow->verifyPayment($showroom, $cancelOrder);
        $cancelOrder = $workflow->approveOrder($showroom, $cancelOrder);
        $workflow->cancelOrder($superAdmin, $cancelOrder, 'Cancelled');

        try {
            $workflow->updateApprovedDeliveryCharge($superAdmin, $cancelOrder->fresh(), '500', false);
            $this->fail('Cancelled order must be blocked.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $delOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000.00']],
        ]);
        $workflow->verifyPayment($showroom, $delOrder);
        $delOrder = $workflow->approveOrder($showroom, $delOrder);
        $workflow->softDeleteOrderBySuperAdmin($superAdmin, $delOrder, 'Deleted', $delOrder->invoice_no);

        try {
            $workflow->updateApprovedDeliveryCharge($superAdmin, Order::withTrashed()->findOrFail($delOrder->id), '500', false);
            $this->fail('Deleted order must be blocked.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }
}
