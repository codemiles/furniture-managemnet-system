<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\InvoicePdfService;
use App\Services\OrderCalculationService;
use App\Services\OrderWorkflowService;
use App\Services\QuickFillParser;
use App\Services\WhatsappMessageService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class MattressChargeTest extends TestCase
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

    public function test_calculation_with_and_without_mattress_and_edit_approved_floor_rule(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $calc = app(OrderCalculationService::class);

        // Without mattress
        $noMattress = $calc->calculate(
            [['quantity' => 1, 'unit_price' => '12000.00']],
            discount: '1200.00',
            deliveryCharge: '1000.00',
            advancePaid: '2000.00',
        );
        $this->assertSame('0.00', $noMattress['mattress_price']);
        $this->assertSame('11800.00', $noMattress['grand_total']);
        $this->assertSame('9800.00', $noMattress['due_amount']);

        // With mattress (12000 - 1200 + 3000 + 1000 = 14800; due = 12800)
        $withMattress = $calc->calculate(
            [['quantity' => 1, 'unit_price' => '12000.00']],
            discount: '1200.00',
            deliveryCharge: '1000.00',
            advancePaid: '2000.00',
            extraDuePaid: '0',
            isForfeited: false,
            mattressPrice: '3000.00',
        );
        $this->assertSame('3000.00', $withMattress['mattress_price']);
        $this->assertSame('14800.00', $withMattress['grand_total']);
        $this->assertSame('12800.00', $withMattress['due_amount']);

        // Full workflow: create, approve, Edit Approved Order with mattress + floor rule
        $sales = $this->makeStaff(UserRole::SalesManager, 'sales-mat@test.local', '01788000101');
        $showroom = $this->makeStaff(UserRole::ShowroomManager, 'showroom-mat@test.local', '01788000102');
        $factory = $this->makeStaff(UserRole::FactoryManager, 'factory-mat@test.local', '01788000103');

        $product = ProductCatalog::query()->create([
            'model_code' => 'C 13',
            'model_name' => 'Teak Bed C13',
            'category' => 'Bed',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-MAT1',
            'full_name' => 'নিখিল চন্দ্র',
            'primary_phone' => '01718829243',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => 'Amtali, Barguna',
            'discount' => '1200.00',
            'mattress_price' => '3000.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '13000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '12000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);

        $this->assertSame('3000.00', $order->mattress_price);
        $this->assertSame('14800.00', $order->grand_total);
        $this->assertSame('1800.00', $order->due_amount);

        // Bangla Short Summary shows mattress line before delivery charge; WhatsApp appends "+ ম্যাট্রেস"
        $summary = $order->formatShortSummaryText(true);
        $this->assertStringContainsString('ম্যাট্রেস: 3,000 টাকা', $summary);
        $this->assertLessThan(strpos($summary, 'ডেলিভারি চার্জ'), strpos($summary, 'ম্যাট্রেস:'));

        $waText = app(WhatsappMessageService::class)->buildMessageForOrder($order, 'invoice');
        $this->assertStringContainsString('+ ম্যাট্রেস', $waText);

        // Invoice HTML & real mPDF contain Mattress row when > 0
        $pdfSvc = app(InvoicePdfService::class);
        $this->assertStringStartsWith('%PDF-', $pdfSvc->renderInvoiceBytes($order, AttachmentType::InvoicePdf));
        $invoiceHtml = view('pdf.invoice', [
            'order' => $order->fresh(['customer', 'items', 'paymentTransactions']),
            'documentTitle' => 'INVOICE',
            'displayInvoiceNo' => $order->invoice_no,
            'isDraft' => false,
            'isAllPaid' => false,
            'qrDataUri' => null,
            'forPrint' => false,
            'company' => $pdfSvc->companyDetails(),
            'terms' => [],
            'logo' => $pdfSvc->resolveLogo(),
            'logoDataUri' => null,
            'logoSource' => 'placeholder',
            'attachmentType' => AttachmentType::InvoicePdf,
            'trackingUrl' => 'https://example.test/t/abc',
            'dueCollected' => 0,
            'invoiceDateDhaka' => '20 Dec 2026',
            'approvedAtDhaka' => '20 Dec 2026, 04:00 PM',
            'generatedAtDhaka' => '20 Dec 2026, 04:00 PM',
            'advanceMethodLabel' => 'Cash',
        ])->render();
        $this->assertStringContainsString('<th>Mattress</th>', $invoiceHtml);
        $this->assertStringContainsString('3,000', $invoiceHtml);

        // Order View: Showroom sees both label and price; Factory sees ONLY "Includes mattress" and NEVER the price
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('🛏️ Includes mattress')
            ->assertSee('৳3,000');

        Livewire::actingAs($factory)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('🛏️ Includes mattress')
            ->assertDontSee('৳3,000')
            ->assertDontSee('3,000');

        // Edit Approved Order floor rule: removing mattress drops grand_total to 11,800 < total_paid 13,000 -> BLOCKED
        try {
            $workflow->editApprovedOrder($showroom, $order, [
                'change_reason' => 'Try removing mattress below paid floor',
                'expected_delivery_date' => $order->expected_delivery_date->toDateString(),
                'discount' => '1200.00',
                'mattress_price' => '0.00',
                'delivery_charge' => '1000.00',
                'items' => [
                    ['order_item_id' => $order->items->first()->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => '12000.00'],
                ],
            ]);
            $this->fail('Expected payment floor exception when new grand total < total paid.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cannot be lower than already paid', $e->getMessage());
        }

        // Order with mattress_price = 0 hides mattress everywhere (summary, invoice, WhatsApp, Order View)
        $orderZero = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'discount' => '0.00',
            'mattress_price' => '0.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '2000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '12000.00'],
            ],
        ]);
        $this->assertStringNotContainsString('ম্যাট্রেস', $orderZero->formatShortSummaryText(true));
        $this->assertStringNotContainsString('+ ম্যাট্রেস', app(WhatsappMessageService::class)->buildMessageForOrder($orderZero, 'invoice'));
        $zeroHtml = view('pdf.invoice', [
            'order' => $orderZero->fresh(['customer', 'items', 'paymentTransactions']),
            'documentTitle' => 'INVOICE',
            'displayInvoiceNo' => $orderZero->invoice_no,
            'isDraft' => false,
            'isAllPaid' => false,
            'qrDataUri' => null,
            'forPrint' => false,
            'company' => $pdfSvc->companyDetails(),
            'terms' => [],
            'logo' => $pdfSvc->resolveLogo(),
            'logoDataUri' => null,
            'logoSource' => 'placeholder',
            'attachmentType' => AttachmentType::InvoicePdf,
            'trackingUrl' => 'https://example.test/t/abc',
            'dueCollected' => 0,
            'invoiceDateDhaka' => '20 Dec 2026',
            'approvedAtDhaka' => '20 Dec 2026, 04:00 PM',
            'generatedAtDhaka' => '20 Dec 2026, 04:00 PM',
            'advanceMethodLabel' => 'Cash',
        ])->render();
        $this->assertStringNotContainsString('<th>Mattress</th>', $zeroHtml);
    }

    public function test_quick_fill_parses_mattress_na_number_unreadable_and_strips_phone_from_address(): void
    {
        $catalog = collect([
            new ProductCatalog([
                'model_code' => 'C 13',
                'model_name' => 'Classic Bed',
                'category' => 'Bed',
                'standard_price' => '12000.00',
                'is_active' => true,
            ]),
        ]);
        $catalog->first()->id = 13;

        $parser = app(QuickFillParser::class);

        // Sample 1: ম্যাট্রেস - N/A
        $sample1 = <<<'TXT'
নাম - নিখিল চন্দ্র
ফোন - 01718829243
ঠিকানা - 7 no ward Amtali pourosova
Amtali thana
Barguna dist
01718829243

প্রোডাক্ট - C 13
কালার - কাঠ কালার।
সাইজ - ৬*৪ ফিট।
কাঠ - মেহেগুনি কাঠ
পলিশ - হ্যান্ড পলিশ।

প্রাইজ - ১০৮০০ টাকা।
ম্যাট্রেস - N/A
ডেলিভারি চার্জ - ১০০০ টাকা

টোটাল - ১১৮০০ টাকা।

এডভান্স - ২০০০ টাকা।

প্রোডাক্ট ডেলিভারি হওয়ার পর ডিউ টাকা - ৯৮০০ টাকা।
TXT;

        $res1 = $parser->parse($sample1, $catalog, null, false);
        $this->assertSame(0.0, $res1['mattress_price']);
        $this->assertSame(10800.0, $res1['items'][0]['unit_price']);
        $this->assertNull($res1['discount']); // manual discount only (no discount line pasted)
        $this->assertSame(1000.0, $res1['delivery_charge']);
        $this->assertSame('found', $res1['checks']['total']['status']);
        $this->assertSame(11800.0, $res1['checks']['total']['calculated']);
        $this->assertSame('found', $res1['checks']['due']['status']);
        $this->assertSame(9800.0, $res1['checks']['due']['calculated']);
        $this->assertStringNotContainsString('01718829243', (string) $res1['delivery_location']);

        $matRow1 = collect($res1['preview'])->firstWhere('key', 'mattress_price');
        $this->assertSame('found', $matRow1['status']);
        $this->assertSame('No mattress', $matRow1['value']);

        // Sample 2: ম্যাট্রেস - ৩০০০ টাকা, টোটাল - ১৪৮০০ টাকা, ডিউ - ১২৮০০ টাকা
        $sample2 = str_replace(
            ['ম্যাট্রেস - N/A', 'টোটাল - ১১৮০০ টাকা।', 'ডিউ টাকা - ৯৮০০ টাকা।'],
            ['ম্যাট্রেস - ৩০০০ টাকা', 'টোটাল - ১৪৮০০ টাকা।', 'ডিউ টাকা - ১২৮০০ টাকা।'],
            $sample1
        );

        $res2 = $parser->parse($sample2, $catalog, null, false);
        $this->assertSame(3000.0, $res2['mattress_price']);
        $this->assertSame(10800.0, $res2['items'][0]['unit_price']);
        $this->assertNull($res2['discount']); // manual discount only
        $this->assertSame('found', $res2['checks']['total']['status']);
        $this->assertSame(14800.0, $res2['checks']['total']['calculated']);
        $this->assertSame('found', $res2['checks']['due']['status']);
        $this->assertSame(12800.0, $res2['checks']['due']['calculated']);

        $matRow2 = collect($res2['preview'])->firstWhere('key', 'mattress_price');
        $this->assertSame('found', $matRow2['status']);
        $this->assertSame('Mattress ৳3,000', $matRow2['value']);

        // Sample 3: Unreadable mattress value -> warning & null
        $sample3 = str_replace('ম্যাট্রেস - N/A', 'ম্যাট্রেস - পরে জানাবো', $sample1);
        $res3 = $parser->parse($sample3, $catalog, null, false);
        $this->assertNull($res3['mattress_price']);
        $matRow3 = collect($res3['preview'])->firstWhere('key', 'mattress_price');
        $this->assertSame('check', $matRow3['status']);
        $this->assertSame('Could not read mattress price', $matRow3['reason']);
    }
}
