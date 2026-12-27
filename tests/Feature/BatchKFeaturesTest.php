<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderInternalNote;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BatchKFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchKPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    private function seedCatalogAndCustomer(User $creator): array
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'BK-SOFA',
            'model_name' => 'Batch K Sofa',
            'category' => 'Sofa',
            'standard_price' => '18000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9201',
            'full_name' => 'Test Buyer K',
            'primary_phone' => '01799001122',
            'created_by_id' => $creator->id,
        ]);

        return [$product, $customer];
    }

    public function test_voice_note_upload_accepts_real_webm_and_mp4_saves_with_order_and_plays_in_order_view(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.bk@rahima.test', '01788110001', 'Sales BK');
        [$product, $customer] = $this->seedCatalogAndCustomer($sales);

        // 1) Real WebM EBML header bytes (often detected by finfo as video/webm)
        $webmBytes = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x02\x42\x85\x81\x02".str_repeat("\x00", 128);
        $webmFile = UploadedFile::fake()->createWithContent('voice-note.webm', $webmBytes);

        $webmResp = $this->actingAs($sales)->post('/erp/orders/voice-note-upload', [
            'voice' => $webmFile,
            'duration' => 14,
        ]);
        $webmResp->assertOk()->assertJson(['ok' => true, 'mime' => 'audio/webm', 'duration' => 14]);
        $webmPath = (string) $webmResp->json('path');
        $this->assertTrue(Storage::disk('local')->exists($webmPath));

        // 2) Real MP4 ftyp header bytes (often detected by finfo as video/mp4)
        $mp4Bytes = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41\x00\x00\x00\x08free".str_repeat("\x00", 128);
        $mp4File = UploadedFile::fake()->createWithContent('voice-note.m4a', $mp4Bytes);

        $mp4Resp = $this->actingAs($sales)->post('/erp/orders/voice-note-upload', [
            'voice' => $mp4File,
            'duration' => 9,
        ]);
        $mp4Resp->assertOk()->assertJson(['ok' => true, 'duration' => 9]);
        $mp4Path = (string) $mp4Resp->json('path');
        $this->assertTrue(Storage::disk('local')->exists($mp4Path));

        // Save order with the uploaded webm voice note -> creates first OrderInternalNote too
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'delivery_charge' => '500',
            'advance_paid' => '0',
            'internal_note' => 'Initial voice + text note',
            'internal_voice_note_path' => $webmPath,
            'internal_voice_note_mime' => 'audio/webm',
            'internal_voice_note_duration_seconds' => 14,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '18000'],
            ],
        ]);

        // Playback on both legacy order voice route and new internal note voice route
        $this->actingAs($sales)->get(route('erp.orders.voice-note', $order))->assertOk();
        $firstNote = $order->internalNotes()->firstOrFail();
        $this->assertSame($sales->id, $firstNote->author_id);
        $this->assertSame($webmPath, $firstNote->voice_path);
        $this->actingAs($sales)->get(route('erp.order-internal-notes.voice', $firstNote))->assertOk();

        // Guest cannot access note voice route
        auth()->logout();
        $this->flushSession();
        $this->get(route('erp.order-internal-notes.voice', $firstNote))->assertRedirect();
    }

    public function test_internal_notes_list_add_hide_orders_count_invoice_note_and_privacy(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createUser(UserRole::SalesManager, 'sales.notes@rahima.test', '01788110011', 'Sales Notes');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.notes@rahima.test', '01788110012', 'Showroom Notes');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.notes@rahima.test', '01788110013', 'Factory Notes');
        [$product, $customer] = $this->seedCatalogAndCustomer($sales);

        $secretInitial = 'SECRET-INITIAL-INTERNAL-NOTE-111';
        $secretFollowUp = 'SECRET-FACTORY-FOLLOWUP-NOTE-222';
        $secretQuickFill = 'SECRET-QUICKFILL-EXTRA-LINE-333';
        $publicInvoiceNote = 'PUBLIC-INVOICE-NOTE-DELIVER-BEFORE-5PM';

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_location' => 'Mirpur Dhaka',
            'invoice_note' => $publicInvoiceNote,
            'quick_fill_extra_notes' => $secretQuickFill,
            'delivery_charge' => '800',
            'advance_paid' => '2000',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'internal_note' => $secretInitial,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '18000'],
            ],
        ]);
        $order = $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);

        // Factory Manager (who can view the order) adds a second internal note without editing the order
        $this->actingAs($factory);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->set('newInternalNoteText', $secretFollowUp)
            ->call('addInternalNote')
            ->assertSee($secretFollowUp)
            ->assertSee('Factory Notes');

        $this->assertSame(2, $order->visibleInternalNotes()->count());

        // Orders list shows note count (2)
        $listComp = Livewire::test(ListOrders::class);
        $listedOrder = $listComp->instance()->getOrders()->first();
        $this->assertSame(2, (int) $listedOrder->visible_internal_notes_count);

        // Non-super-admin cannot hide a note
        $followUpNote = OrderInternalNote::query()->where('body', $secretFollowUp)->firstOrFail();
        $this->actingAs($factory);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->call('hideInternalNote', $followUpNote->id)
            ->assertForbidden();

        // Short Summary includes both visible notes marked Staff only
        $summary = $order->fresh()->formatShortSummaryText(true);
        $this->assertStringContainsString('Staff only', $summary);
        $this->assertStringContainsString($secretInitial, $summary);
        $this->assertStringContainsString($secretFollowUp, $summary);

        // PRIVACY CHECKS: invoice_note IS on invoice; internal notes + quick_fill_extra_notes are NEVER in customer outputs
        $invoiceHtml = view('pdf.invoice', [
            'order' => $order->fresh(['customer', 'items.product', 'paymentTransactions', 'salesManager']),
            'isDraft' => false,
            'forPrint' => false,
            'company' => config('company'),
            'terms' => [],
            'documentTitle' => 'INVOICE',
            'displayInvoiceNo' => $order->invoice_no,
            'attachmentType' => AttachmentType::InvoicePdf,
            'trackingUrl' => url('/t/'.$order->short_code),
            'qrDataUri' => null,
            'logoDataUri' => null,
            'logoSource' => 'none',
            'advanceMethodLabel' => 'Cash',
            'dueCollected' => 0.0,
            'invoiceDateDhaka' => '27 Dec 2026',
            'approvedAtDhaka' => '27 Dec 2026, 10:00 PM',
            'generatedAtDhaka' => '27 Dec 2026, 10:00 PM',
        ])->render();

        $this->assertStringContainsString($publicInvoiceNote, $invoiceHtml);
        $this->assertStringNotContainsString($secretInitial, $invoiceHtml);
        $this->assertStringNotContainsString($secretFollowUp, $invoiceHtml);
        $this->assertStringNotContainsString($secretQuickFill, $invoiceHtml);

        $waService = app(WhatsappMessageService::class);
        foreach (['order_confirmed', 'ready_for_delivery', 'delivered_all_paid'] as $tpl) {
            $msg = $waService->buildMessageForOrder($order, $tpl);
            $this->assertStringNotContainsString($secretInitial, $msg);
            $this->assertStringNotContainsString($secretFollowUp, $msg);
            $this->assertStringNotContainsString($secretQuickFill, $msg);
        }

        $trackResp = $this->get('/t/'.$order->short_code);
        $trackResp->assertOk();
        $trackResp->assertDontSee($secretInitial);
        $trackResp->assertDontSee($secretFollowUp);
        $trackResp->assertDontSee($secretQuickFill);

        // Super admin CAN hide a note -> hidden from visible list & Short Summary
        $this->actingAs($superAdmin);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->call('hideInternalNote', $followUpNote->id)
            ->assertSuccessful();

        $this->assertSame(1, $order->visibleInternalNotes()->count());
        $this->assertStringNotContainsString($secretFollowUp, $order->fresh()->formatShortSummaryText(true));
    }

    public function test_empty_delivery_charge_does_not_become_free_unless_explicit_zero_or_free_ticked(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.del@rahima.test', '01788110021', 'Sales Del');
        [$product, $customer] = $this->seedCatalogAndCustomer($sales);

        // Batch N rule: empty delivery charge without is_free_delivery is saved as Not decided yet (NOT Free)
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'is_free_delivery' => false,
            'delivery_charge' => '',
            'advance_paid' => '0',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '18000'],
            ],
        ]);

        $this->assertFalse($order->isFreeDelivery());
        $this->assertTrue($order->isDeliveryNotDecided());
    }
}
