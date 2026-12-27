<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\QuickFillParser;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class ManualUnitPriceAndDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(UserRole $role, string $email, string $phone): User
    {
        $user = User::query()->create([
            'name' => $role->label(),
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('StrongPass@2026!'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_selecting_model_does_not_autofill_unit_price_requires_price_and_warns_unusual_prices(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager, 'sales-man@test.local', '01777000101');
        $factory = $this->makeStaff(UserRole::FactoryManager, 'factory-man@test.local', '01777000102');

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Classic Bed C-13',
            'category' => 'Bed',
            'standard_price' => '13500.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-MAN1',
            'full_name' => 'Manual Price Customer',
            'primary_phone' => '01711002233',
            'created_by_id' => $sales->id,
        ]);

        // Helper hint shows catalog price for sales, warns below 50% (< 6750) and above 200% (> 27000), hidden for factory
        $this->actingAs($sales);
        $hintNormal = (string) OrderResource::unitPriceHelperHtml($product->id, '10800');
        $this->assertStringContainsString('Catalog price: ৳13,500', $hintNormal);
        $this->assertStringNotContainsString('Price looks unusual', $hintNormal);

        $hintLow = (string) OrderResource::unitPriceHelperHtml($product->id, '5000');
        $this->assertStringContainsString('⚠️ Price looks unusual (catalog ৳13,500) — please check.', $hintLow);

        $hintHigh = (string) OrderResource::unitPriceHelperHtml($product->id, '30000');
        $this->assertStringContainsString('⚠️ Price looks unusual (catalog ৳13,500) — please check.', $hintHigh);

        $this->actingAs($factory);
        $this->assertNull(OrderResource::unitPriceHelperHtml($product->id, '5000'));

        // Selecting a model on CreateOrder does NOT auto-fill unit_price, and saving without unit_price fails clearly
        $component = Livewire::actingAs($sales)
            ->test(CreateOrder::class);

        $itemKey = array_key_first($component->get('data.items'));
        $this->assertNotNull($itemKey);

        $component
            ->set("data.items.{$itemKey}.product_id", $product->id)
            ->assertSet("data.items.{$itemKey}.unit_price", null)
            ->assertSet('data.discount', null)
            ->assertSee('Catalog price: ৳13,500')
            ->set('data.customer_id', $customer->id)
            ->set('data.fulfillment_source', FulfillmentSource::Factory->value)
            ->set('data.expected_delivery_date', now()->addDays(7)->toDateString())
            ->set('data.delivery_location', 'Mirpur, Dhaka')
            ->call('create')
            ->assertHasFormErrors(["items.{$itemKey}.unit_price"]);

        // Entering an unusual price (< 50% of 13,500 = 5,000) shows warning AND STILL ALLOWS SAVING; discount stays 0
        $component
            ->set("data.items.{$itemKey}.unit_price", '5000')
            ->set('data.is_free_delivery', true)
            ->assertSee('Price looks unusual (catalog ৳13,500) — please check.')
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Order::query()->with('items')->latest('id')->firstOrFail();
        $this->assertSame('5000.00', $created->items->first()->unit_price);
        $this->assertSame('0.00', $created->discount);
        $this->assertSame('5000.00', $created->grand_total);
    }

    public function test_quick_fill_manual_price_and_discount_cases_a_through_f(): void
    {
        $product = new ProductCatalog([
            'model_code' => 'C 13',
            'model_name' => 'Classic Bed',
            'category' => 'Bed',
            'standard_price' => '13500.00',
            'is_active' => true,
        ]);
        $product->id = 13;
        $catalog = collect([$product]);

        $parser = app(QuickFillParser::class);

        // Case (a): "প্রাইজ - ১০৮০০ টাকা", qty 1 -> unit 10,800, discount EMPTY (null)
        $caseA = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - ঢাকা\nপ্রোডাক্ট - C 13\nপ্রাইজ - ১০৮০০ টাকা\nডেলিভারি চার্জ - ১০০০ টাকা\nটোটাল - ১১৮০০ টাকা";
        $resA = $parser->parse($caseA, $catalog, null, false);
        $this->assertSame(10800.0, $resA['items'][0]['unit_price']);
        $this->assertNull($resA['discount']);
        $this->assertSame('found', $resA['checks']['total']['status']);
        $this->assertSame(11800.0, $resA['checks']['total']['calculated']);

        // Case (b): same + "ডিসকাউন্ট - ৫০০ টাকা" -> unit 10,800, discount 500
        $caseB = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - ঢাকা\nপ্রোডাক্ট - C 13\nপ্রাইজ - ১০৮০০ টাকা\nডিসকাউন্ট - ৫০০ টাকা\nডেলিভারি চার্জ - ১০০০ টাকা\nটোটাল - ১১৩০০ টাকা";
        $resB = $parser->parse($caseB, $catalog, null, false);
        $this->assertSame(10800.0, $resB['items'][0]['unit_price']);
        $this->assertSame(500.0, $resB['discount']);
        $this->assertSame('found', $resB['checks']['total']['status']);
        $this->assertSame(11300.0, $resB['checks']['total']['calculated']);

        // Case (c): qty 2 + "প্রাইজ - ৬০০০ টাকা" -> unit 3,000 + ⚠️ confirm
        $caseC = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - ঢাকা\nপ্রোডাক্ট - C 13\nপরিমাণ - ২\nপ্রাইজ - ৬০০০ টাকা";
        $resC = $parser->parse($caseC, $catalog, null, false);
        $this->assertSame(3000.0, $resC['items'][0]['unit_price']);
        $priceRowC = collect($resC['preview'])->firstWhere('key', 'item_0_price');
        $this->assertSame('check', $priceRowC['status']);
        $this->assertStringContainsString('Price ৳6,000 for 2 pcs → unit ৳3,000, please confirm', (string) $priceRowC['reason']);

        // Case (d): no price line -> ❌ Price not found
        $caseD = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - ঢাকা\nপ্রোডাক্ট - C 13";
        $resD = $parser->parse($caseD, $catalog, null, false);
        $this->assertNull($resD['items'][0]['unit_price']);
        $priceRowD = collect($resD['preview'])->firstWhere('key', 'item_0_price');
        $this->assertSame('missing', $priceRowD['status']);
        $this->assertSame('Price not found', $priceRowD['reason']);

        // Case (e): "প্রাইজ - ১০৮০ টাকা" (typo < 50% of 13,500) -> unit 1,080 + ⚠️ unusual price
        $caseE = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - ঢাকা\nপ্রোডাক্ট - C 13\nপ্রাইজ - ১০৮০ টাকা";
        $resE = $parser->parse($caseE, $catalog, null, false);
        $this->assertSame(1080.0, $resE['items'][0]['unit_price']);
        $priceRowE = collect($resE['preview'])->firstWhere('key', 'item_0_price');
        $this->assertSame('check', $priceRowE['status']);
        $this->assertStringContainsString('Price looks unusual (catalog ৳13,500) — please check.', (string) $priceRowE['reason']);

        // Case (f): total check with and without mattress
        $caseFWithMattress = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - ঢাকা\nপ্রোডাক্ট - C 13\nপ্রাইজ - ১০৮০০ টাকা\nম্যাট্রেস - ৩০০০ টাকা\nডেলিভারি চার্জ - ১০০০ টাকা\nটোটাল - ১৪৮০০ টাকা";
        $resF = $parser->parse($caseFWithMattress, $catalog, null, false);
        $this->assertSame(10800.0, $resF['items'][0]['unit_price']);
        $this->assertNull($resF['discount']);
        $this->assertSame(3000.0, $resF['mattress_price']);
        $this->assertSame('found', $resF['checks']['total']['status']);
        $this->assertSame(14800.0, $resF['checks']['total']['calculated']);
    }
}
