<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\InvoicePdfService;
use App\Support\BengaliLanguageToFont;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InvoiceThemePdfTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrderFixture(array $orderOverrides = [], array $itemsData = []): Order
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = User::query()->create([
            'name' => 'Md Shakil Khan',
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => 'sales.inv.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => UserRole::SalesManager,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $sales->syncRoles([UserRole::SalesManager->value]);

        static $custSeq = 1;
        $seqNum = $custSeq++;

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-00'.str_pad((string) (10 + $seqNum), 2, '0', STR_PAD_LEFT),
            'full_name' => 'নিখিল চন্দ্র',
            'primary_phone' => '0171882924'.$seqNum,
            'area_thana' => 'Amtali',
            'district' => 'Barguna',
            'created_by_id' => $sales->id,
        ]);

        $order = Order::query()->create(array_merge([
            'invoice_no' => 'INV-0007',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => '7 no ward Amtali pourosova, Amtali, Barguna',
            'sub_total' => '12000.00',
            'discount' => '1200.00',
            'delivery_charge' => '1000.00',
            'grand_total' => '11800.00',
            'advance_paid' => '2000.00',
            'total_paid' => '2000.00',
            'due_amount' => '9800.00',
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::OrderApproved,
            'is_payment_verified' => true,
            'approved_at' => now(),
            'revision_no' => 0,
        ], $orderOverrides));

        $defaultItems = count($itemsData) > 0 ? $itemsData : [
            [
                'code' => 'C-13',
                'name' => 'Sofa Cum Bed',
                'qty' => 1,
                'price' => '12000.00',
                'wood' => 'Meheguni',
                'color' => 'কাঠ কালার',
                'size' => 'Regular',
            ],
        ];

        foreach ($defaultItems as $idx => $it) {
            $product = ProductCatalog::query()->create([
                'model_code' => $it['code'].'-'.uniqid(),
                'model_name' => $it['name'],
                'category' => 'Furniture',
                'standard_price' => $it['price'],
                'is_active' => true,
            ]);

            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'model_code_snapshot' => $it['code'],
                'model_name_snapshot' => $it['name'],
                'quantity' => $it['qty'],
                'unit_price' => $it['price'],
                'line_total' => number_format((float) $it['price'] * (int) $it['qty'], 2, '.', ''),
                'wood_type' => $it['wood'],
                'polish_color' => $it['color'],
                'size_type' => $it['size'],
            ]);
        }

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'collected_by_id' => $sales->id,
            'transaction_type' => TransactionType::Advance,
            'amount' => $order->advance_paid,
            'payment_method' => PaymentMethod::Bkash,
            'paid_at' => now(),
        ]);

        return $order->fresh(['customer', 'items', 'paymentTransactions', 'salesManager']);
    }

    public function test_memo_themed_invoices_render_cleanly_for_all_four_types_with_bangla_bold_and_config_company(): void
    {
        config([
            'app.url' => 'https://rahimaenterprise.com',
        ]);

        $service = app(InvoicePdfService::class);

        // (a) 1-item order with Bangla bold customer name
        $order1 = $this->makeOrderFixture();
        $this->assertSame('https://rahimaenterprise.com/track-order?t='.$order1->tracking_token, $service->buildTrackingUrl($order1));
        $this->assertSame('rahimaenterprise.com/track', $service->formatShortTrackDomain());

        $pdf1 = $service->renderInvoiceBytes($order1, AttachmentType::InvoicePdf);
        $this->assertStringStartsWith('%PDF-', $pdf1);
        $this->assertLessThan(250 * 1024, strlen($pdf1));

        // Verify Online version HTML (no signatures, computer-generated note, no QR domain URL)
        $company = $service->companyDetails();
        $baseViewData = [
            'order' => $order1,
            'isDraft' => false,
            'company' => $company,
            'terms' => $service->resolveTerms($company),
            'documentTitle' => 'INVOICE',
            'displayInvoiceNo' => 'INV-0007',
            'attachmentType' => AttachmentType::InvoicePdf,
            'trackingUrl' => $service->buildTrackingUrl($order1),
            'qrDataUri' => $service->generateQrDataUri($service->buildTrackingUrl($order1)),
            'logoDataUri' => $service->resolveLogo()['data_uri'],
            'logoSource' => $service->resolveLogo()['source'],
            'advanceMethodLabel' => 'bKash',
            'dueCollected' => 0.0,
            'invoiceDateDhaka' => '19 Dec 2026',
            'approvedAtDhaka' => '19 Dec 2026, 09:00 PM',
            'generatedAtDhaka' => '19 Dec 2026, 09:00 PM',
        ];

        $onlineHtml = view('pdf.invoice', $baseViewData + ['forPrint' => false])->render();

        $this->assertStringContainsString('RAHIMA ENTERPRISE', $onlineHtml);
        $this->assertStringNotContainsString('ENTERPRICE', $onlineHtml);
        $this->assertStringContainsString('Shop No-24/32 Rupnagar R/A (Main Road), Mirpur, Dhaka-1216', $onlineHtml);
        $this->assertStringContainsString('01901090672, 01777251612', $onlineHtml);
        $this->assertStringNotContainsString('Showroom Address (Demo)', $onlineHtml);
        $this->assertStringNotContainsString('01700000000', $onlineHtml);
        $this->assertStringContainsString('নিখিল চন্দ্র', $onlineHtml);
        $this->assertStringContainsString('Color / Polish: কাঠ কালার', $onlineHtml);
        $this->assertStringContainsString('Scan to track your order &amp; payment', $onlineHtml);
        $this->assertStringNotContainsString('rahimaenterprise.com/track', $onlineHtml);
        $this->assertStringNotContainsString($order1->tracking_token, $onlineHtml);
        $this->assertStringContainsString('Terms &amp; Conditions', $onlineHtml);
        $this->assertSame(1, substr_count($onlineHtml, 'Advance deposit of the ordered product is non-refundable.'));
        $this->assertStringContainsString('This is a computer-generated invoice and does not require a signature.', $onlineHtml);
        $this->assertStringNotContainsString("Receiver's Signature", $onlineHtml);

        // Verify Print version HTML (shows both signature lines, no computer-generated note)
        $printHtml = view('pdf.invoice', $baseViewData + ['forPrint' => true])->render();
        $this->assertStringContainsString("Receiver's Signature", $printHtml);
        $this->assertStringContainsString('Authorized Signature', $printHtml);
        $this->assertStringNotContainsString('computer-generated invoice', $printHtml);

        $pdfPrint = $service->renderInvoiceBytes($order1, AttachmentType::InvoicePdf, forPrint: true);
        $this->assertStringStartsWith('%PDF-', $pdfPrint);
        $this->assertLessThan(250 * 1024, strlen($pdfPrint));

        // Verify BengaliLanguageToFont routes 'bn' to notosansbengali and keeps 'en' on default font
        $langMap = new BengaliLanguageToFont;
        $this->assertSame([false, 'notosansbengali'], $langMap->getLanguageOptions('bn', false));
        $this->assertNotSame('notosansbengali', $langMap->getLanguageOptions('en', false)[1]);

        // (b) 4-item order
        $order4 = $this->makeOrderFixture([
            'invoice_no' => 'INV-0008',
            'sub_total' => '165000.00',
            'discount' => '5000.00',
            'delivery_charge' => '2500.00',
            'grand_total' => '162500.00',
            'advance_paid' => '50000.00',
            'total_paid' => '50000.00',
            'due_amount' => '112500.00',
        ], [
            ['code' => 'SOFA-101', 'name' => 'Royal Chesterfield Sofa', 'qty' => 1, 'price' => '55000.00', 'wood' => 'Shegun', 'color' => 'Dark Walnut', 'size' => 'Regular'],
            ['code' => 'BED-201', 'name' => 'Teak King Bed', 'qty' => 1, 'price' => '60000.00', 'wood' => 'Shegun', 'color' => 'Natural Lacquer', 'size' => 'Regular'],
            ['code' => 'DIN-301', 'name' => 'Imperial Dining Set', 'qty' => 1, 'price' => '35000.00', 'wood' => 'Meheguni', 'color' => 'কাঠ কালার', 'size' => 'Regular'],
            ['code' => 'WRD-401', 'name' => 'Wardrobe Classic', 'qty' => 1, 'price' => '15000.00', 'wood' => 'Meheguni', 'color' => 'Teak Polish', 'size' => 'Regular'],
        ]);
        $pdf4 = $service->renderInvoiceBytes($order4, AttachmentType::InvoicePdf);
        $this->assertStringStartsWith('%PDF-', $pdf4);
        $this->assertLessThan(300 * 1024, strlen($pdf4));

        // (c) Revised invoice R1
        $order1->update(['revision_no' => 1]);
        $pdfRev = $service->renderInvoiceBytes($order1->fresh(), AttachmentType::RevisedInvoicePdf);
        $this->assertStringStartsWith('%PDF-', $pdfRev);
        $this->assertLessThan(300 * 1024, strlen($pdfRev));

        // (d) ALL PAID invoice
        $order1->update([
            'total_paid' => '11800.00',
            'due_amount' => '0.00',
            'payment_status' => PaymentStatus::AllPaid,
            'internal_status' => OrderStatus::Delivered,
            'delivered_at' => now(),
        ]);
        $pdfPaid = $service->renderInvoiceBytes($order1->fresh(), AttachmentType::AllPaidInvoicePdf);
        $this->assertStringStartsWith('%PDF-', $pdfPaid);
        $this->assertLessThan(300 * 1024, strlen($pdfPaid));

        // (e) Draft Order Slip uses same theme
        $pdfDraft = $service->renderDraftSlipBytes($order1->fresh());
        $this->assertStringStartsWith('%PDF-', $pdfDraft);
        $this->assertLessThan(300 * 1024, strlen($pdfDraft));
    }

    public function test_check_server_warns_when_production_app_url_is_localhost_or_http(): void
    {
        config([
            'app.env' => 'production',
            'app.url' => 'http://127.0.0.1:8000',
        ]);

        Artisan::call('erp:check-server');
        $output = Artisan::output();

        $this->assertStringContainsString('Production APP_URL (HTTPS)', $output);
        $this->assertStringContainsString('MISSING', $output);
    }
}
