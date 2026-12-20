<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServicingTicketStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\ServicingTicket;
use App\Models\User;
use App\Models\WhatsappLog;
use App\Services\InvoicePdfService;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use App\Support\WhatsappLink;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class WhatsappLinksTest extends TestCase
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

    public function test_bangladesh_phone_normalization_handles_all_common_formats(): void
    {
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('01718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('+8801718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('8801718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('008801718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('1718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('88001718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('+880 1718-829 243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('০১৭১৮৮২৯২৪৩'));
        $this->assertNull(WhatsappLink::normalizeBangladeshPhone(''));
        $this->assertNull(WhatsappLink::normalizeBangladeshPhone('123'));
    }

    public function test_all_order_whatsapp_urls_target_the_customers_own_number_and_format_templates(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        config(['app.url' => 'https://erp.rahimaenterprise.com']);

        $sales = $this->makeStaff(UserRole::SalesManager, 'sales-wa@test.local', '01799000111');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-WA1',
            'full_name' => 'নিখিল চন্দ্র',
            'primary_phone' => '01718-829 243',
            'created_by_id' => $sales->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-0008',
            'tracking_token' => 'wa-token-001-123456789012345678901234',
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::OrderApproved,
            'expected_delivery_date' => '2027-01-05',
            'sub_total' => 13500,
            'delivery_charge' => 0,
            'grand_total' => 13500,
            'advance_paid' => 3500,
            'total_paid' => 3500,
            'due_amount' => 10000,
            'payment_status' => PaymentStatus::PartialPaid,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        // Add 5 items -> template shows max 3 + "+ 2 more items"
        foreach ([
            ['SOFA-101', 'Royal Sofa', 1],
            ['BED-201', 'Teak Bed', 1],
            ['DIN-301', 'Dining Set', 2],
            ['WRD-401', 'Wardrobe', 1],
            ['CHR-501', 'Chair', 4],
        ] as [$code, $name, $qty]) {
            $prod = ProductCatalog::query()->create([
                'model_code' => $code,
                'model_name' => $name,
                'category' => 'Furniture',
                'standard_price' => '2000.00',
                'is_active' => true,
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $prod->id,
                'model_code_snapshot' => $code,
                'model_name_snapshot' => $name,
                'quantity' => $qty,
                'unit_price' => '2000.00',
                'line_total' => (string) (2000 * $qty),
            ]);
        }

        $this->assertNotEmpty($order->short_code);
        $this->assertGreaterThanOrEqual(10, strlen((string) $order->short_code));

        $service = app(OrderWorkflowService::class);
        $wa = app(WhatsappMessageService::class);

        $invoiceUrl = $service->buildWhatsappInvoiceUrl($order);
        $confirmUrl = $service->buildWhatsappConfirmationUrl($order, 'Check polish color');
        $readyUrl = $service->buildWhatsappReadyUrl($order);

        $this->assertStringStartsWith('https://wa.me/8801718829243?text=', $invoiceUrl);
        $this->assertStringStartsWith('https://wa.me/8801718829243?text=', $confirmUrl);
        $this->assertStringStartsWith('https://wa.me/8801718829243?text=', $readyUrl);

        $decodedInvoice = rawurldecode($invoiceUrl);
        $this->assertStringContainsString('*নিখিল চন্দ্র*', $decodedInvoice);
        $this->assertStringContainsString('*INV-0008*', $decodedInvoice);
        $this->assertStringContainsString('Royal Sofa (SOFA-101) × 1, Teak Bed (BED-201) × 1, Dining Set (DIN-301) × 2 + 2 more items', $decodedInvoice);
        $this->assertStringContainsString('05 Jan 2027', $decodedInvoice);
        $this->assertStringContainsString('৳13,500', $decodedInvoice);
        $this->assertStringContainsString('*৳10,000*', $decodedInvoice);
        $this->assertStringNotContainsString('.00', $decodedInvoice);
        $this->assertStringContainsString("https://erp.rahimaenterprise.com/i/{$order->short_code}", $decodedInvoice);
        $this->assertStringContainsString("https://erp.rahimaenterprise.com/t/{$order->short_code}", $decodedInvoice);
        $this->assertStringContainsString('*RAHIMA ENTERPRISE*', $decodedInvoice);

        // Polish confirmation uses #polished-photos short link
        $decodedConfirm = rawurldecode($confirmUrl);
        $this->assertStringContainsString("https://erp.rahimaenterprise.com/t/{$order->short_code}#polished-photos", $decodedConfirm);

        // Ready with due > 0
        $decodedReady = rawurldecode($readyUrl);
        $this->assertStringContainsString('ডেলিভারির জন্য প্রস্তুত 🎉', $decodedReady);
        $this->assertStringContainsString('ডেলিভারির সময় পরিশোধ করতে হবে: *৳10,000*', $decodedReady);

        // Ready with due = 0 uses paid line instead
        $order->forceFill(['due_amount' => 0, 'total_paid' => 13500])->save();
        $decodedReadyPaid = $wa->buildMessageForOrder($order, 'ready_to_deliver');
        $this->assertStringContainsString('✅ সম্পূর্ণ পেমেন্ট পরিশোধিত', $decodedReadyPaid);
        $this->assertStringNotContainsString('ডেলিভারির সময় পরিশোধ করতে হবে', $decodedReadyPaid);

        // Cancelled template has ONLY tracking link (no /i/ invoice link)
        $decodedCancelled = $wa->buildMessageForOrder($order, 'order_cancelled');
        $this->assertStringContainsString("https://erp.rahimaenterprise.com/t/{$order->short_code}", $decodedCancelled);
        $this->assertStringNotContainsString('/i/', $decodedCancelled);
    }

    public function test_short_links_serve_latest_invoice_and_tracking_and_enforce_404_and_rate_limit(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $showroom = $this->makeStaff(UserRole::ShowroomManager, 'showroom-short@test.local', '01799000301');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-SH1',
            'full_name' => 'Short Link Buyer',
            'primary_phone' => '01711223399',
            'district' => 'Dhaka',
            'created_by_id' => $showroom->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-SH01',
            'tracking_token' => 'short-track-token-123456789012345678901234',
            'customer_id' => $customer->id,
            'sales_manager_id' => $showroom->id,
            'showroom_manager_id' => $showroom->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::OrderApproved,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'sub_total' => 15000,
            'delivery_charge' => 0,
            'grand_total' => 15000,
            'advance_paid' => 5000,
            'total_paid' => 5000,
            'due_amount' => 10000,
            'payment_status' => PaymentStatus::PartialPaid,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        // Wrong code -> 404
        $this->get('/i/WrongCode12')->assertNotFound();
        $this->get('/t/WrongCode12')->assertNotFound();

        // /t/{code} opens Tier 2 tracking page cleanly
        $this->get('/t/'.$order->short_code)
            ->assertOk()
            ->assertSee('INV-SH01')
            ->assertSee('Short Link Buyer');

        // /i/{code} opens initial invoice PDF inline, then revised, then ALL PAID
        $pdfSvc = app(InvoicePdfService::class);
        $initial = $pdfSvc->generateAndAttach($order, AttachmentType::InvoicePdf, $showroom);
        $res1 = $this->get('/i/'.$order->short_code);
        $res1->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('inline', (string) $res1->headers->get('content-disposition'));
        $this->assertStringContainsString($initial->caption, (string) $res1->headers->get('content-disposition'));

        $order->update(['revision_no' => 1]);
        $revised = $pdfSvc->generateAndAttach($order, AttachmentType::RevisedInvoicePdf, $showroom);
        $res2 = $this->get('/i/'.$order->short_code);
        $res2->assertOk();
        $this->assertStringContainsString($revised->caption, (string) $res2->headers->get('content-disposition'));

        $order->update(['all_paid_invoice_generated_at' => now(), 'payment_status' => PaymentStatus::AllPaid, 'due_amount' => 0]);
        $allPaid = $pdfSvc->generateAndAttach($order, AttachmentType::AllPaidInvoicePdf, $showroom);
        $res3 = $this->get('/i/'.$order->short_code);
        $res3->assertOk();
        $this->assertStringContainsString($allPaid->caption, (string) $res3->headers->get('content-disposition'));

        // Rate limit check (30/min per IP)
        $rateKey = 'public_track_token:'.sha1('127.0.0.1');
        for ($i = 0; $i < 35; $i++) {
            RateLimiter::hit($rateKey, 60);
        }
        $this->get('/i/'.$order->short_code)->assertStatus(429);
        $this->get('/t/'.$order->short_code)->assertStatus(429);
        RateLimiter::clear($rateKey);
    }

    public function test_sent_count_resend_confirmation_share_pdf_log_and_factory_block(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $showroom = $this->makeStaff(UserRole::ShowroomManager, 'showroom-wa2@test.local', '01799000201');
        $admin = $this->makeStaff(UserRole::Admin, 'admin-wa2@test.local', '01799000202');
        $superAdmin = $this->makeStaff(UserRole::SuperAdmin, 'super-wa2@test.local', '01799000203');
        $factory = $this->makeStaff(UserRole::FactoryManager, 'factory-wa2@test.local', '01799000204');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-WA2',
            'full_name' => 'রহিমা বেগম',
            'primary_phone' => '01711223344',
            'alt_phone' => '01855667788',
            'created_by_id' => $showroom->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-WA02',
            'tracking_token' => 'wa-token-002-123456789012345678901234',
            'customer_id' => $customer->id,
            'sales_manager_id' => $showroom->id,
            'showroom_manager_id' => $showroom->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::Delivered,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'sub_total' => 20000,
            'delivery_charge' => 1000,
            'grand_total' => 21000,
            'advance_paid' => 5000,
            'total_paid' => 21000,
            'due_amount' => 0,
            'payment_status' => PaymentStatus::AllPaid,
            'is_payment_verified' => true,
            'revision_no' => 1,
            'approved_at' => now()->subDays(2),
            'delivered_at' => now(),
        ]);

        $wa = app(WhatsappMessageService::class);

        // Role visibility: showroom, admin, super_admin can see; factory_manager NEVER sees them
        foreach ([$showroom, $admin, $superAdmin] as $allowedUser) {
            $this->assertTrue($wa->canShowAllPaidButton($allowedUser, $order));
            $this->assertTrue($wa->canShowRevisedButton($allowedUser, $order));
            $this->assertFalse($wa->canShowCancelledButton($allowedUser, $order));
        }

        $this->assertFalse(WhatsappMessageService::canUse($factory));
        $this->assertFalse($wa->canShowAllPaidButton($factory, $order));
        $this->assertFalse($wa->canShowRevisedButton($factory, $order));
        $this->assertFalse($wa->canShowServicingButton($factory, $order));
        $this->assertFalse($wa->canShowCancelledButton($factory, $order));

        // Before sending: Order View shows "Not sent" and "Send"
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Not sent')
            ->assertSee('Send')
            ->call('logWhatsappPdfAction', 'pdf_share');

        $this->assertDatabaseHas('whatsapp_logs', [
            'order_id' => $order->id,
            'message_type' => 'pdf_share',
            'user_id' => $showroom->id,
        ]);

        // Open once -> Sent 1×, Resend button, and Resend confirmation prompt
        $altResult = $wa->openAndLog($showroom, $order, 'all_paid_invoice', 'alt');
        $this->assertStringStartsWith('https://wa.me/8801855667788?text=', (string) $altResult['url']);
        $this->assertStringContainsString('ALL PAID', rawurldecode((string) $altResult['url']));
        $this->assertInstanceOf(WhatsappLog::class, $altResult['log']);

        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('✓ Sent 1×')
            ->assertSee('Resend')
            ->mountAction('send_all_paid_whatsapp')
            ->assertSee('Already sent 1 time')
            ->assertSee('Send again');

        // Second send -> Sent 2×
        $wa->openAndLog($admin, $order, 'all_paid_invoice', 'primary');
        $stats = $wa->sentStatsFor($order->fresh('whatsappLogs.user'), 'all_paid_invoice');
        $this->assertSame(2, $stats['count']);
        $this->assertSame($admin->name, $stats['last_by']);

        // Servicing ticket: opened -> servicing_opened, completed -> servicing_completed
        $ticket = ServicingTicket::query()->create([
            'order_id' => $order->id,
            'created_by_id' => $showroom->id,
            'issue_details' => 'Leg polish scratch',
            'servicing_cost' => 0,
            'status' => ServicingTicketStatus::Required,
        ]);
        $order->unsetRelation('servicingTickets');
        $this->assertSame('servicing_opened', $wa->servicingMessageTypeFor($order));
        $srvOpen = $wa->openAndLog($showroom, $order, 'servicing_opened', 'primary');
        $this->assertStringContainsString('সার্ভিসিং অনুরোধ আমরা পেয়েছি', rawurldecode((string) $srvOpen['url']));

        $ticket->update(['status' => ServicingTicketStatus::Done, 'resolved_at' => now()]);
        $order->unsetRelation('servicingTickets');
        $this->assertSame('servicing_completed', $wa->servicingMessageTypeFor($order));
        $srvDone = $wa->openAndLog($showroom, $order, 'servicing_completed', 'primary');
        $this->assertStringContainsString('সার্ভিসিং সম্পন্ন হয়েছে', rawurldecode((string) $srvDone['url']));

        // Factory manager NEVER sees WhatsApp card on Order View
        Livewire::actingAs($factory)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertDontSee('Share PDF')
            ->assertDontSee('ALL PAID invoice');

        // Factory manager is forbidden from calling openAndLog
        $this->expectException(AuthorizationException::class);
        $wa->openAndLog($factory, $order, 'invoice', 'primary');
    }
}
