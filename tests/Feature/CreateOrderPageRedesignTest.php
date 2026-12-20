<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class CreateOrderPageRedesignTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(UserRole $role): User
    {
        $user = User::query()->create([
            'name' => $role->label().' CO',
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.co.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_sales_and_showroom_create_and_edit_order_with_redesigned_ui_controls(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->makeStaff(UserRole::SalesManager);
        $showroom = $this->makeStaff(UserRole::ShowroomManager);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0501',
            'full_name' => 'Farhana Akter',
            'primary_phone' => '01755667788',
            'street_address' => 'House 12, Road 4',
            'area_thana' => 'Mirpur',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $p1 = ProductCatalog::query()->create([
            'model_code' => 'SOFA-101',
            'model_name' => 'Royal Sofa',
            'category' => 'Sofa',
            'standard_price' => '30000.00',
            'is_active' => true,
        ]);
        $p2 = ProductCatalog::query()->create([
            'model_code' => 'BED-201',
            'model_name' => 'Teak Bed',
            'category' => 'Bed',
            'standard_price' => '45000.00',
            'is_active' => true,
        ]);
        $p3 = ProductCatalog::query()->create([
            'model_code' => 'DIN-301',
            'model_name' => 'Dining Set',
            'category' => 'Dining',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $p1->id,
            'available_qty' => 5,
            'display_qty' => 1,
        ]);

        // 1. Sales Manager sees New Order, Create Order, Quick Fill card, no Drag & Drop
        $this->actingAs($sales)
            ->get('/erp/orders/create')
            ->assertOk()
            ->assertSee('New Order')
            ->assertSee('Create Order')
            ->assertSee('Got a WhatsApp order?')
            ->assertDontSee('Drag & Drop');

        // Sales creates a 3-item Factory order using the new UI controls
        $salesForm = Livewire::actingAs($sales)
            ->test(CreateOrder::class)
            ->call('selectCustomer', $customer->id)
            ->assertSet('sameAsCustomerAddress', true)
            ->call('setDeliveryDateDays', 15);

        $firstUuid = array_key_first($salesForm->get('data.items'));

        $salesForm
            ->call('selectItemModel', $firstUuid, $p1->id)
            ->call('stepItemQuantity', $firstUuid, 1) // qty = 2
            ->call('setItemWood', $firstUuid, 'Meheguni')
            ->call('setItemSizeType', $firstUuid, 'Regular')
            ->call('addOrderItem');

        $allUuids = array_keys($salesForm->get('data.items'));
        $secondUuid = $allUuids[1];
        $this->assertTrue($salesForm->get("collapsedItems.{$firstUuid}"));

        $salesForm
            ->call('selectItemModel', $secondUuid, $p2->id)
            ->call('setItemWood', $secondUuid, 'Shegun')
            ->call('setItemSizeType', $secondUuid, 'Custom')
            ->set("data.items.{$secondUuid}.custom_size", '7x6 ft')
            ->call('addOrderItem');

        $thirdUuid = array_keys($salesForm->get('data.items'))[2];
        $salesForm
            ->call('selectItemModel', $thirdUuid, $p3->id)
            ->set('data.discount', '5000')
            ->set('data.delivery_charge', '2000')
            ->set('data.advance_paid', '20000')
            ->call('setAdvanceMethod', PaymentMethod::Bkash->value)
            ->call('submitOrderForm', false)
            ->assertHasNoErrors();

        $salesOrder = Order::query()->with('items')->latest('id')->firstOrFail();
        $this->assertSame(OrderStatus::PendingApproval, $salesOrder->internal_status);
        $this->assertCount(3, $salesOrder->items);
        $this->assertSame(127000.0, (float) $salesOrder->grand_total); // (60k + 45k + 25k) - 5k + 2k

        // 2. Edit Order before approval renders same layout with "Save Changes"
        $this->actingAs($sales)
            ->get("/erp/orders/{$salesOrder->id}/edit")
            ->assertOk()
            ->assertSee('Edit Order')
            ->assertSee('Save Changes');

        Livewire::actingAs($sales)
            ->test(EditOrder::class, ['record' => $salesOrder->getRouteKey()])
            ->set('data.delivery_charge', '2500')
            ->call('submitOrderForm', false)
            ->assertHasNoErrors();

        $this->assertSame(2500.0, (float) $salesOrder->fresh()->delivery_charge);

        // 3. Showroom Manager sees "Create & Approve", sees stock availability on Showroom Stock, and direct-approves
        $this->flushSession();
        $this->actingAs($showroom)
            ->get('/erp/orders/create')
            ->assertOk()
            ->assertSee('Create & Approve');

        $srForm = Livewire::actingAs($showroom)
            ->test(CreateOrder::class)
            ->call('selectCustomer', $customer->id)
            ->call('setFulfillmentSource', FulfillmentSource::ShowroomStock->value)
            ->call('setDeliveryDateDays', 7);

        $srUuid = array_key_first($srForm->get('data.items'));
        $srForm
            ->call('openItemModelPicker', $srUuid)
            ->assertSee('5 available')
            ->call('selectItemModel', $srUuid, $p1->id)
            ->set('data.advance_paid', '10000')
            ->call('setAdvanceMethod', PaymentMethod::Cash->value)
            ->call('submitOrderForm', false)
            ->assertHasNoErrors();

        $directOrder = Order::query()->latest('id')->firstOrFail();
        $this->assertSame(OrderStatus::ReadyToDelivery, $directOrder->internal_status);
        $this->assertSame(4, (int) ShowroomStock::query()->where('product_id', $p1->id)->value('available_qty'));
    }
}
