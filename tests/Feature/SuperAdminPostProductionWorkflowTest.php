<?php

namespace Tests\Feature;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class SuperAdminPostProductionWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_super_admin_can_perform_all_post_production_showroom_steps_and_history_records_role(): void
    {
        $superAdmin = User::factory()->create([
            'name' => 'Super Admin Ops',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SuperAdmin->value,
            'status' => 'active',
        ]);
        $showroom = User::factory()->create([
            'name' => 'Showroom Approver',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::ShowroomManager->value,
            'status' => 'active',
        ]);
        $sales = User::factory()->create([
            'name' => 'Sales Exec',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);
        $factory = User::factory()->create([
            'name' => 'Factory Mgr',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::FactoryManager->value,
            'status' => 'active',
        ]);
        $admin = User::factory()->create([
            'name' => 'Regular Admin',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::Admin->value,
            'status' => 'active',
        ]);

        $cat = ProductCategory::query()->create(['name' => 'SA PostProd '.uniqid()]);
        $product = ProductCatalog::query()->create([
            'category' => $cat->name,
            'model_code' => 'SAPP-'.strtoupper(substr(uniqid(), -4)),
            'model_name' => 'Teak Dining',
            'standard_price' => 30000,
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-SAPP-'.uniqid(),
            'full_name' => 'PostProd Customer',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->addDays(5)->toDateString(),
            'delivery_charge' => 1000,
            'advance_paid' => 10000,
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 30000]],
        ]);
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $order = $workflow->markFactoryUnderstood($factory, $order);
        $order = $workflow->confirmProduction($factory, $order, 'Karigor A');
        $order = $workflow->markProductionDone($factory, $order);

        // At ProductionDone: SuperAdmin & ShowroomManager can startPolish; regular Admin cannot
        $this->assertTrue(Gate::forUser($superAdmin)->allows('startPolish', $order));
        $this->assertTrue(Gate::forUser($showroom)->allows('startPolish', $order));
        $this->assertFalse(Gate::forUser($admin)->allows('startPolish', $order));

        // 1. Start Polish
        $order = $workflow->startPolish($superAdmin, $order);
        $this->assertSame(OrderStatus::PolishRunning, $order->internal_status);
        $this->assertSame(UserRole::SuperAdmin->value, $order->statusHistory()->first()->changed_by_role);

        // 2. Verify Showroom QC
        $this->assertTrue(Gate::forUser($superAdmin)->allows('verifyShowroomQc', $order));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('sendCustomerConfirmation', $order));
        $order = $workflow->verifyShowroomQualityCheck($superAdmin, $order, true);
        $this->assertNotNull($order->showroom_qc_verified_at);
        $this->assertSame($superAdmin->id, $order->showroom_qc_verified_by_id);

        // 3. Mark Ready to Deliver
        $this->assertTrue(Gate::forUser($superAdmin)->allows('markReadyToDelivery', $order));
        $order = $workflow->markReadyToDelivery($superAdmin, $order);
        $this->assertSame(OrderStatus::ReadyToDelivery, $order->internal_status);

        // 4. Collect partial pre-delivery due
        $this->assertTrue(Gate::forUser($superAdmin)->allows('collectDue', $order));
        $order = $workflow->collectPreDeliveryDue($superAdmin, $order, 5000, PaymentMethod::Bkash, 'Partial');
        $this->assertSame('16000.00', (string) $order->due_amount);

        // 5. Mark Delivered (settling remaining due)
        $this->assertTrue(Gate::forUser($superAdmin)->allows('markDelivered', $order));
        $order = $workflow->markDelivered($superAdmin, $order, [
            'delivery_method' => DeliveryMethod::CompanyVan->value,
            'due_payment_method' => PaymentMethod::Cash->value,
            'full_due_confirmed' => true,
        ]);
        $this->assertSame(OrderStatus::Delivered, $order->internal_status);
        $this->assertSame(PaymentStatus::AllPaid, $order->payment_status);
        $this->assertSame('0.00', (string) $order->due_amount);

        // Both Admin and SuperAdmin can create orders directly
        $adminOrder = $workflow->createOrder($admin, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->addDays(7)->toDateString(),
            'delivery_charge' => 500,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 30000]],
        ]);
        $this->assertSame(OrderStatus::PendingApproval, $adminOrder->internal_status);
        $this->assertSame(UserRole::Admin->value, $adminOrder->statusHistory()->first()->changed_by_role);

        $superAdminOrder = $workflow->createOrder($superAdmin, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->addDays(7)->toDateString(),
            'delivery_charge' => 500,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 30000]],
        ]);
        $this->assertSame(OrderStatus::PendingApproval, $superAdminOrder->internal_status);
        $this->assertSame(UserRole::SuperAdmin->value, $superAdminOrder->statusHistory()->first()->changed_by_role);
    }
}
