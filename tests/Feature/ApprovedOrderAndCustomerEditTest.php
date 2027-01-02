<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class ApprovedOrderAndCustomerEditTest extends TestCase
{
    use DatabaseTransactions;

    public function test_super_admin_and_showroom_can_edit_approved_order_customer_details_and_track_edits(): void
    {
        $superAdmin = User::factory()->create([
            'name' => 'Shakil SuperAdmin',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SuperAdmin->value,
            'status' => 'active',
        ]);
        $showroom = User::factory()->create([
            'name' => 'Showroom Mgr',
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

        $cat = ProductCategory::query()->create(['name' => 'EditTrack Cat '.uniqid()]);
        $product = ProductCatalog::query()->create([
            'category' => $cat->name,
            'model_code' => 'ET-'.strtoupper(substr(uniqid(), -4)),
            'model_name' => 'EditTrack Bed',
            'standard_price' => 25000,
            'is_active' => true,
        ]);
        $phone1 = '017'.random_int(10000000, 99999999);
        $phone2 = '018'.random_int(10000000, 99999999);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-ET-'.uniqid(),
            'full_name' => 'Original Customer',
            'primary_phone' => $phone1,
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->addDays(6)->toDateString(),
            'delivery_charge' => 500,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 25000]],
        ]);
        $order = $workflow->approveOrder($showroom, $order);

        // Policies: SuperAdmin & ShowroomManager can edit approved order & customer; FactoryManager cannot
        $this->assertTrue(Gate::forUser($superAdmin)->allows('editApproved', $order));
        $this->assertTrue(Gate::forUser($showroom)->allows('editApproved', $order));
        $this->assertFalse(Gate::forUser($factory)->allows('editApproved', $order));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('update', $customer));
        $this->assertTrue(Gate::forUser($showroom)->allows('update', $customer));
        $this->assertFalse(Gate::forUser($factory)->allows('update', $customer));

        // 1. Super Admin edits approved order including Customer Name & Phone
        $updated = $workflow->editApprovedOrder($superAdmin, $order, [
            'change_reason' => 'Customer corrected name and phone',
            'customer_full_name' => 'Corrected Customer Name',
            'customer_primary_phone' => $phone2,
            'delivery_location' => 'Dhanmondi 27, Dhaka',
        ]);

        $this->assertSame(1, (int) $updated->revision_no);
        $customer->refresh();
        $this->assertSame('Corrected Customer Name', $customer->full_name);
        $this->assertSame($phone2, $customer->primary_phone);
        $this->assertSame(1, (int) $customer->edit_count);
        $this->assertSame($superAdmin->id, (int) $customer->last_edited_by_id);

        // Order View shows "Edited 1x"
        $this->actingAs($superAdmin);
        Livewire::test(ViewOrder::class, ['record' => $updated->getRouteKey()])
            ->assertSee('Edited 1x');

        // 2. Super Admin edits customer directly from Customer panel -> edit_count becomes 2
        Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm([
                'full_name' => 'Corrected Customer Name 2',
                'primary_phone' => $phone2,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();
        $this->assertSame(2, (int) $customer->edit_count);

        // Customer View shows "Edited 2x" and editor name
        Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertSee('Edited 2x')
            ->assertSee('Shakil SuperAdmin');
    }

    public function test_readymade_source_works_standalone_without_factory_or_showroom_stock(): void
    {
        $showroom = User::factory()->create([
            'name' => 'Showroom RM',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::ShowroomManager->value,
            'status' => 'active',
        ]);
        $sales = User::factory()->create([
            'name' => 'Sales RM',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);
        $factory = User::factory()->create([
            'name' => 'Factory RM',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::FactoryManager->value,
            'status' => 'active',
        ]);

        $cat = ProductCategory::query()->create(['name' => 'Readymade Cat '.uniqid()]);
        $product = ProductCatalog::query()->create([
            'category' => $cat->name,
            'model_code' => 'RM-'.strtoupper(substr(uniqid(), -4)),
            'model_name' => 'Readymade Table',
            'standard_price' => 15000,
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-RM-'.uniqid(),
            'full_name' => 'Walk-in Buyer',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'created_by_id' => $sales->id,
        ]);

        // Zero showroom stock exists for $product, yet Readymade order approves cleanly without touching stock or factory
        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Readymade->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->toDateString(),
            'delivery_charge' => 0,
            'is_free_delivery' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 15000]],
        ]);
        $approved = $workflow->approveOrder($showroom, $order);

        $this->assertSame(FulfillmentSource::Readymade, $approved->fulfillment_source);
        $this->assertSame('Readymade', $approved->fulfillment_source->label());
        $this->assertSame(OrderStatus::ReadyToDelivery, $approved->internal_status);
        $this->assertFalse(Gate::forUser($factory)->allows('view', $approved));
        $this->assertDatabaseMissing('stock_movements', ['reference_type' => 'order', 'reference_id' => $approved->id]);
    }
}
