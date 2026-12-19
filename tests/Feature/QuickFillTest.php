<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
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

class QuickFillTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(UserRole $role): User
    {
        $user = User::query()->create([
            'name' => $role->label().' QF',
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.qf.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_parses_the_exact_bangla_customer_message_sample_accurately(): void
    {
        $c13 = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Classic Bed C-13',
            'category' => 'Bed',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        $sample = <<<'TEXT'
নাম - নিখিল চন্দ্র
ফোন - 01718829243
ঠিকানা - 7 no ward Amtali pourosova
Amtali thana
Barguna dist
প্রোডাক্ট - C 13
কালার - কাঠ কালার।
সাইজ - ৬*৪ ফিট।
কাঠ - মেহেগুনি কাঠ
পলিশ - হ্যান্ড পলিশ।
প্রাইজ - ১০৮০০ টাকা।
ডেলিভারি চার্জ - ১০০০ টাকা
টোটাল - ১১৮০০ টাকা।
এডভান্স - ২০০০ টাকা।
প্রোডাক্ট ডেলিভারি হওয়ার পর ডিউ টাকা - ৯৮০০ টাকা।
TEXT;

        $parsed = app(QuickFillParser::class)->parse($sample);

        $this->assertSame('নিখিল চন্দ্র', $parsed['customer']['name']);
        $this->assertSame('01718829243', $parsed['customer']['phone']);
        $this->assertTrue($parsed['customer']['phone_valid']);
        $this->assertNull($parsed['customer']['existing_id']);
        $this->assertSame("7 no ward Amtali pourosova\nAmtali thana\nBarguna dist", $parsed['delivery_location']);
        $this->assertSame('7 no ward Amtali pourosova', $parsed['customer']['street_address']);
        $this->assertSame('Amtali', $parsed['customer']['area_thana']);
        $this->assertSame('Barguna', $parsed['customer']['district']);
        $this->assertCount(1, $parsed['items']);
        $this->assertSame($c13->id, $parsed['items'][0]['product_id']);
        $this->assertSame('C-13', $parsed['items'][0]['model_code']);
        $this->assertSame('found', $parsed['items'][0]['match_status']);
        $this->assertSame(1, $parsed['items'][0]['quantity']);
        $this->assertSame('কাঠ কালার', $parsed['items'][0]['polish_color']);
        $this->assertSame('Regular', $parsed['items'][0]['size_type']);
        $this->assertNull($parsed['items'][0]['custom_size']);
        $this->assertSame('Meheguni', $parsed['items'][0]['wood_type']);
        $this->assertSame(1200.0, $parsed['discount']);
        $this->assertSame(1000.0, $parsed['delivery_charge']);
        $this->assertSame(2000.0, $parsed['advance_paid']);
        $this->assertNull($parsed['advance_payment_method']);
        $this->assertSame('found', $parsed['checks']['total']['status']);
        $this->assertSame(11800.0, $parsed['checks']['total']['calculated']);
        $this->assertSame('found', $parsed['checks']['due']['status']);
        $this->assertSame(9800.0, $parsed['checks']['due']['calculated']);
        $this->assertSame([], $parsed['unmatched_lines']);

        $advanceRow = collect($parsed['preview'])->firstWhere('key', 'advance_paid');
        $this->assertSame('check', $advanceRow['status']);
        $this->assertSame('Select payment method', $advanceRow['reason']);
    }

    public function test_model_normalization_unknown_model_existing_phone_custom_size_higher_price_two_products_and_short_summary(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->makeStaff(UserRole::SalesManager);

        $sofa = ProductCatalog::query()->create([
            'model_code' => 'SOFA-101',
            'model_name' => 'Royal Sofa',
            'category' => 'Sofa',
            'standard_price' => '40000.00',
            'is_active' => true,
        ]);

        $bed = ProductCatalog::query()->create([
            'model_code' => 'BED-201',
            'model_name' => 'King Teak Bed',
            'category' => 'Bed',
            'standard_price' => '50000.00',
            'is_active' => true,
        ]);

        $existing = Customer::query()->create([
            'customer_code' => 'CUST-0042',
            'full_name' => 'Rafiqul Islam',
            'primary_phone' => '01711223344',
            'created_by_id' => $sales->id,
        ]);

        $parser = app(QuickFillParser::class);

        // 1. "sofa101", custom size "7x5", higher price, bKash method, unmatched line
        $p1 = $parser->parse("Product: sofa101\nSize: 7x5\nPrice: 45000\nWood: Shegun\nAdvance: 5000 bKash\nRandom extra note");
        $this->assertSame($sofa->id, $p1['items'][0]['product_id']);
        $this->assertSame('Custom', $p1['items'][0]['size_type']);
        $this->assertSame('7x5', $p1['items'][0]['custom_size']);
        $this->assertSame('Shegun', $p1['items'][0]['wood_type']);
        $this->assertSame(0.0, $p1['discount']);
        $this->assertSame(PaymentMethod::Bkash->value, $p1['advance_payment_method']);
        $this->assertContains('Random extra note', $p1['unmatched_lines']);

        $priceRow = collect($p1['preview'])->firstWhere('key', 'item_0_price');
        $this->assertSame('check', $priceRow['status']);
        $this->assertStringContainsString('higher than the catalog price', (string) $priceRow['reason']);

        // 2. "SOFA - 101" + existing customer phone + differing name warning
        $p2 = $parser->parse("Model - SOFA - 101\nPhone: +880 1711-223344\nName: Rafiq Different");
        $this->assertSame($sofa->id, $p2['items'][0]['product_id']);
        $this->assertSame($existing->id, $p2['customer']['existing_id']);

        $nameRow = collect($p2['preview'])->firstWhere('key', 'name');
        $this->assertSame('check', $nameRow['status']);
        $this->assertStringContainsString('Name differs from saved customer', (string) $nameRow['reason']);

        // 3. Unknown model
        $pUnknown = $parser->parse("Product: ZZZ-99999\nPrice: 10000");
        $this->assertNull($pUnknown['items'][0]['product_id']);
        $this->assertSame('missing', $pUnknown['items'][0]['match_status']);
        $this->assertSame(0.0, $pUnknown['discount']);

        // 4. Two products in one paste
        $twoProducts = <<<'TEXT'
Name: Karim Mia
Phone: 01812345678
Product: sofa101
Qty: 2
Price: 38000
Product: BED-201
Qty: 1
Color: Dark Walnut
Wood: সেগুন
Price: 48000
Delivery charge: 1500
Advance: 20000 Nagad
Total: 125500
Due: 105500
TEXT;
        $pTwo = $parser->parse($twoProducts);
        $this->assertCount(2, $pTwo['items']);
        $this->assertSame($sofa->id, $pTwo['items'][0]['product_id']);
        $this->assertSame(2, $pTwo['items'][0]['quantity']);
        $this->assertSame($bed->id, $pTwo['items'][1]['product_id']);
        $this->assertSame('Shegun', $pTwo['items'][1]['wood_type']);
        $this->assertSame(6000.0, $pTwo['discount']);
        $this->assertSame(PaymentMethod::Nagad->value, $pTwo['advance_payment_method']);
        $this->assertSame('found', $pTwo['checks']['total']['status']);
        $this->assertSame('found', $pTwo['checks']['due']['status']);

        // 5. Pasted Short Summary format
        $shortSummary = <<<'TEXT'
নাম : Pinaki
ফোন : 01533763326
ঠিকানা : Narayanganj

মডেল : SOFA-101
কালার : Tetul Bici
সাইজ : ৬×৪ ফিট
কাঠ : Meheguni
পলিশ : হ্যান্ড পলিশ

প্রাইস : 40000 টাকা
ডিসকাউন্ট : 1500 টাকা
ডিসকাউন্টের পর : 38500 টাকা
ডেলিভারি চার্জ : 1000 টাকা
----------------------
টোটাল : 39500 টাকা
এডভান্স : 2000 টাকা
ডেলিভারির পর ডিউ : 37500 টাকা
TEXT;
        $pSummary = $parser->parse($shortSummary);
        $this->assertSame('Pinaki', $pSummary['customer']['name']);
        $this->assertSame('01533763326', $pSummary['customer']['phone']);
        $this->assertSame($sofa->id, $pSummary['items'][0]['product_id']);
        $this->assertSame('Regular', $pSummary['items'][0]['size_type']);
        $this->assertSame(1500.0, $pSummary['discount']);
        $this->assertSame(1000.0, $pSummary['delivery_charge']);
        $this->assertSame(2000.0, $pSummary['advance_paid']);
        $this->assertSame('found', $pSummary['checks']['total']['status']);
        $this->assertSame('found', $pSummary['checks']['due']['status']);
        $this->assertSame([], $pSummary['unmatched_lines']);
    }

    public function test_create_order_quick_fill_fills_without_saving_and_creates_customer_and_order_on_submit(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->makeStaff(UserRole::SalesManager);

        ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Classic Bed C-13',
            'category' => 'Bed',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        $sample = <<<'TEXT'
নাম - নিখিল চন্দ্র
ফোন - 01718829243
ঠিকানা - 7 no ward Amtali pourosova
Amtali thana
Barguna dist
প্রোডাক্ট - C 13
কালার - কাঠ কালার।
সাইজ - ৬*৪ ফিট।
কাঠ - মেহেগুনি কাঠ
পলিশ - হ্যান্ড পলিশ।
প্রাইজ - ১০৮০০ টাকা।
ডেলিভারি চার্জ - ১০০০ টাকা
টোটাল - ১১৮০০ টাকা।
এডভান্স - ২০০০ টাকা।
প্রোডাক্ট ডেলিভারি হওয়ার পর ডিউ টাকা - ৯৮০০ টাকা।
TEXT;

        // 1. Isolated QuickFillModal parses and previews without touching CreateOrder
        $modal = Livewire::actingAs($sales)
            ->test(\App\Livewire\QuickFillModal::class, ['userId' => $sales->id])
            ->assertSee('Discard pasted text?')
            ->assertSee('Restored your last paste')
            ->assertDontSee('@click.self', false)
            ->call('parseText', '')
            ->assertSet('step', 'input')
            ->assertSee('Please paste a customer message first.')
            ->call('parseText', $sample)
            ->assertSet('step', 'preview')
            ->assertSee('Quick Fill Preview')
            ->assertSee('নিখিল চন্দ্র');

        $parsedPayload = $modal->get('parsed');
        $modal->call('applyToForm')->assertDispatched('quick-fill-apply');

        // 2. CreateOrder receives 'quick-fill-apply' and fills form WITHOUT saving to DB
        $component = Livewire::actingAs($sales)
            ->test(CreateOrder::class)
            ->assertActionVisible('quick_fill')
            ->call('onQuickFillApply', $parsedPayload)
            ->assertSet('quickFillApplied', true)
            ->assertSet('data.use_new_customer', true)
            ->assertSet('data.new_customer_full_name', 'নিখিল চন্দ্র')
            ->assertSet('data.new_customer_phone', '01718829243')
            ->assertSet('data.new_customer_area_thana', 'Amtali')
            ->assertSet('data.new_customer_district', 'Barguna')
            ->assertSet('data.discount', '1200.00')
            ->assertSet('data.delivery_charge', '1000.00')
            ->assertSet('data.advance_paid', '2000.00');

        // Nothing saved automatically on Apply!
        $this->assertFalse(Customer::query()->where('primary_phone', '01718829243')->exists());
        $this->assertSame(0, Order::query()->count());

        // User reviews, selects delivery date & payment method, and clicks Submit
        $component
            ->set('data.expected_delivery_date', now()->addDays(5)->toDateString())
            ->set('data.advance_payment_method', PaymentMethod::Bkash->value)
            ->call('create')
            ->assertHasNoFormErrors();

        $customer = Customer::query()->where('primary_phone', '01718829243')->first();
        $order = Order::query()->first();

        $this->assertNotNull($customer);
        $this->assertSame('নিখিল চন্দ্র', $customer->full_name);
        $this->assertSame('Amtali', $customer->area_thana);
        $this->assertSame('Barguna', $customer->district);
        $this->assertNotNull($order);
        $this->assertSame($customer->id, $order->customer_id);
        $this->assertSame(1200.0, (float) $order->discount);
        $this->assertSame(1000.0, (float) $order->delivery_charge);
        $this->assertSame(11800.0, (float) $order->grand_total);
        $this->assertSame(9800.0, (float) $order->due_amount);
    }

    public function test_delivery_location_never_contains_phone_number(): void
    {
        $parser = app(QuickFillParser::class);

        // Case A: Phone number inline at end of address
        $inline = "নাম - নিখিল\nফোন - 01718829243\nঠিকানা - 7 no ward Amtali pourosova\nAmtali thana\nBarguna dist, 01718829243\nপ্রোডাক্ট - C 13";
        $resA = $parser->parse($inline);
        $this->assertStringNotContainsString('01718829243', (string) $resA['delivery_location']);
        $this->assertSame('Barguna', $resA['customer']['district']);

        // Case B: Standalone phone line inside address block
        $standalone = "নাম - নিখিল\nঠিকানা - 7 no ward Amtali pourosova\nAmtali thana\nBarguna dist\n01718829243\nপ্রোডাক্ট - C 13";
        $resB = $parser->parse($standalone);
        $this->assertStringNotContainsString('01718829243', (string) $resB['delivery_location']);
        $this->assertSame('01718829243', $resB['customer']['phone']);
    }

    public function test_product_model_view_page_and_new_order_preselection(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->makeStaff(UserRole::SalesManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Sofa Cum Bed',
            'category' => 'Sofa',
            'standard_price' => '13500.00',
            'default_wood_type' => 'Meheguni',
            'default_polish_color' => 'Walnut',
            'is_active' => true,
        ]);

        \App\Models\ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 4,
            'display_qty' => 1,
        ]);

        // SuperAdmin sees clean model view, Edit, Archive, stock, price, no "View Product Catalog"
        $this->actingAs($admin)
            ->get("/erp/product-catalogs/{$product->id}")
            ->assertOk()
            ->assertSee('Sofa Cum Bed')
            ->assertSee('C-13 · Sofa')
            ->assertSee('Active')
            ->assertSee('৳ 13,500')
            ->assertSee('Meheguni')
            ->assertSee('Walnut')
            ->assertSee('4 available · 1 on display')
            ->assertSee('Edit')
            ->assertDontSee('View Product Catalog');

        // Archive toggle works for Admin tier
        Livewire::actingAs($admin)
            ->test(\App\Filament\Resources\ProductCatalogResource\Pages\ViewProductCatalog::class, ['record' => $product->getRouteKey()])
            ->call('toggleArchive');
        $this->assertFalse($product->fresh()->is_active);

        // Reactivate so Sales can create an order with it
        $product->refresh()->update(['is_active' => true]);
        $this->flushSession();

        // Sales sees "+ New Order with this model" and does NOT see Edit
        $this->actingAs($sales)
            ->get("/erp/product-catalogs/{$product->id}")
            ->assertOk()
            ->assertSee('+ New Order with this model')
            ->assertDontSee('Archive model');

        // CreateOrder with ?product_id= pre-selects this model in the first item
        $this->actingAs($sales)
            ->get("/erp/orders/create?product_id={$product->id}")
            ->assertOk();

        Livewire::actingAs($sales)
            ->withQueryParams(['product_id' => $product->id])
            ->test(CreateOrder::class)
            ->assertOk()
            ->assertSet('data.items', fn ($items): bool => collect($items)->first()['product_id'] === $product->id);
    }
}
