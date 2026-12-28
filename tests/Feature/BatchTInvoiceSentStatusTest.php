<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Models\WhatsappLog;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use App\Support\InvoiceDeliveryStatus;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BatchTInvoiceSentStatusTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role, string $name): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $name,
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.t.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_invoice_sent_labels_tabs_counts_price_change_manual_mark_and_role_access(): void
    {
        Storage::fake('local');

        $superAdmin = $this->createStaff(UserRole::SuperAdmin, 'Super Admin T');
        $showroom = $this->createStaff(UserRole::ShowroomManager, 'Showroom T');
        $sales = $this->createStaff(UserRole::SalesManager, 'Sales T');
        $factory = $this->createStaff(UserRole::FactoryManager, 'Factory T');

        $product = ProductCatalog::query()->create([
            'model_code' => 'BED-T1',
            'model_name' => 'Batch T Bed',
            'category' => 'Bed',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create(['product_id' => $product->id, 'available_qty' => 20, 'display_qty' => 1]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-T001',
            'full_name' => 'Invoice Status Client',
            'primary_phone' => '01744556677',
            'street_address' => 'Road 2',
            'area_thana' => 'Banani',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $wa = app(WhatsappMessageService::class);

        $makeApproved = function () use ($workflow, $sales, $showroom, $customer, $product): Order {
            $o = $workflow->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'advance_paid' => '5000.00',
                'advance_payment_method' => PaymentMethod::Bkash->value,
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000.00']],
            ]);
            $workflow->verifyPayment($showroom, $o);

            return $workflow->approveOrder($showroom, $o);
        };

        // 1. Pending approval order -> NO invoice label
        $pending = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000.00']],
        ]);
        $this->assertNull(InvoiceDeliveryStatus::forOrder($pending));

        // 2. Approved order with ONLY a tracking message -> stays "Invoice not sent"
        $trackingOnly = $makeApproved();
        WhatsappLog::query()->create([
            'order_id' => $trackingOnly->id,
            'message_type' => 'tracking',
            'phone' => $customer->primary_phone,
            'user_id' => $showroom->id,
            'opened_at' => now(),
        ]);
        $this->assertSame('not_sent', InvoiceDeliveryStatus::forOrder($trackingOnly)['state']);

        // 3. Old order with existing 'invoice' log -> shows "Invoice sent · <date>"
        $sentOrder = $makeApproved();
        WhatsappLog::query()->create([
            'order_id' => $sentOrder->id,
            'message_type' => 'invoice',
            'phone' => $customer->primary_phone,
            'user_id' => $showroom->id,
            'opened_at' => now()->subHours(2),
        ]);
        $sentInfo = InvoiceDeliveryStatus::forOrder($sentOrder);
        $this->assertSame('sent', $sentInfo['state']);
        $this->assertStringStartsWith('Invoice sent · ', $sentInfo['label']);
        $this->assertSame('Showroom T', $sentInfo['sent_by']);

        // 4. Sent order whose delivery charge is then changed -> "Send updated invoice" (orange) & belongs in "Invoice not sent" tab!
        $needsUpdateOrder = $makeApproved();
        WhatsappLog::query()->create([
            'order_id' => $needsUpdateOrder->id,
            'message_type' => 'invoice',
            'phone' => $customer->primary_phone,
            'user_id' => $showroom->id,
            'opened_at' => now()->subMinutes(10),
        ]);
        $needsUpdateOrder = $workflow->updateApprovedDeliveryCharge($showroom, $needsUpdateOrder, '1200', false, 'Van fare');
        $updInfo = InvoiceDeliveryStatus::forOrder($needsUpdateOrder);
        $this->assertSame('needs_update', $updInfo['state']);
        $this->assertSame('Send updated invoice', $updInfo['label']);

        // 5. Mark as sent & Mark as not sent (never deletes old log rows, keeps history)
        $manualOrder = $makeApproved();
        $this->assertSame('not_sent', InvoiceDeliveryStatus::forOrder($manualOrder)['state']);
        $wa->markInvoiceAsSent($showroom, $manualOrder, 'Handed printed copy');
        $this->assertSame('sent', InvoiceDeliveryStatus::forOrder($manualOrder->fresh())['state']);
        $wa->markInvoiceAsNotSent($showroom, $manualOrder, 'Tapped by mistake');
        $this->assertSame('not_sent', InvoiceDeliveryStatus::forOrder($manualOrder->fresh())['state']);
        $this->assertSame(2, WhatsappLog::query()->where('order_id', $manualOrder->id)->count());

        // 6. Cancelled and soft-deleted orders -> NO invoice label
        $cancelled = $makeApproved();
        $workflow->cancelOrder($superAdmin, $cancelled, 'Cancelled');
        $this->assertNull(InvoiceDeliveryStatus::forOrder($cancelled->fresh()));

        $deleted = $makeApproved();
        $workflow->softDeleteOrderBySuperAdmin($superAdmin, $deleted, 'Duplicate', $deleted->invoice_no);
        $this->assertNull(InvoiceDeliveryStatus::forOrder(Order::withTrashed()->findOrFail($deleted->id)));

        // 7. Tab counts & filtering in Orders list (Showroom Manager):
        //    not_sent tab = trackingOnly + needsUpdateOrder + manualOrder (3)
        //    sent tab = sentOrder (1)
        $this->actingAs($showroom);
        $component = Livewire::test(ListOrders::class);
        $chips = collect($component->instance()->getStatusChips())->keyBy('key');
        $this->assertSame(3, $chips['invoice_not_sent']['count']);
        $this->assertSame(1, $chips['invoice_sent']['count']);

        $component
            ->call('setStatusChip', 'invoice_not_sent')
            ->assertSee($trackingOnly->invoice_no)
            ->assertSee($needsUpdateOrder->invoice_no)
            ->assertSee($manualOrder->invoice_no)
            ->assertDontSee($sentOrder->invoice_no)
            ->call('setStatusChip', 'invoice_sent')
            ->assertSee($sentOrder->invoice_no)
            ->assertDontSee($trackingOnly->invoice_no);

        // Order View shows label + sender name
        $this->actingAs($showroom)
            ->get("/erp/orders/{$sentOrder->id}")
            ->assertOk()
            ->assertSee('Invoice sent · ')
            ->assertSee('Showroom T');

        $this->flushSession();

        // 8. Factory Manager does NOT see invoice tabs or invoice labels
        $this->actingAs($factory);
        $factoryChips = collect(Livewire::test(ListOrders::class)->instance()->getStatusChips())->keyBy('key');
        $this->assertFalse($factoryChips->has('invoice_not_sent'));
        $this->assertFalse($factoryChips->has('invoice_sent'));
    }
}
