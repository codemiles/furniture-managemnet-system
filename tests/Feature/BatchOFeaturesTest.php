<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Rules\BangladeshPhoneRule;
use App\Services\OrderInternalNoteService;
use App\Services\OrderWorkflowService;
use App\Services\QuickFillParser;
use App\Services\WhatsappMessageService;
use App\Support\BangladeshPhone;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BatchOFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name, UserStatus $status = UserStatus::Active): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchOPass88'),
            'role' => $role,
            'status' => $status,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_all_bangladesh_phone_formats_two_numbers_customer_matching_and_invalid_preservation(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.bo@rahima.test', '01788440001', 'Sales BO');
        $existing = Customer::query()->create([
            'customer_code' => 'CUST-9501',
            'full_name' => 'Existing Phone Customer',
            'primary_phone' => '01712345678',
            'created_by_id' => $sales->id,
        ]);

        $formats = [
            '01712 345 678',
            '01712-345678',
            '+8801712345678',
            '+88 01712-345678',
            '+880 1712 345 678',
            '8801712345678',
            '008801712345678',
            '০১৭১২-৩৪৫৬৭৮',
            '(01712).345.678',
            "\u{200E}+880\u{00A0}1712\u{200B}345678\u{200F}",
        ];

        $rule = new BangladeshPhoneRule;
        $parser = app(QuickFillParser::class);

        foreach ($formats as $raw) {
            $this->assertSame('01712345678', BangladeshPhone::clean($raw), "Failed cleaning: {$raw}");
            $this->assertTrue(BangladeshPhone::isValid($raw), "Failed valid check: {$raw}");

            $failed = false;
            $rule->validate('phone', $raw, function () use (&$failed): void {
                $failed = true;
            });
            $this->assertFalse($failed, "BangladeshPhoneRule rejected: {$raw}");

            // Quick Fill matches existing customer after cleaning (no duplicate customer)
            $parsed = $parser->parse("নাম - Existing Phone Customer\nফোন - {$raw}\nঠিকানা - Dhaka");
            $this->assertSame('01712345678', $parsed['customer']['phone']);
            $this->assertSame($existing->id, $parsed['customer']['existing_id']);
        }

        // Two pasted numbers -> first is primary, second kept in unmatched_lines for Short Summary extra text
        $twoParsed = $parser->parse("নাম - Two Num\nফোন - +880 1712 345 678 / 01811-223344\nঠিকানা - Dhaka");
        $this->assertSame('01712345678', $twoParsed['customer']['phone']);
        $this->assertStringContainsString('01811223344', implode("\n", $twoParsed['unmatched_lines']));

        // Really invalid number -> kept as typed text, never silently dropped, fails rule with clear message
        $invalidRaw = '017123-bad';
        $this->assertFalse(BangladeshPhone::isValid($invalidRaw));
        $this->assertSame($invalidRaw, BangladeshPhone::dehydrate($invalidRaw));
        $invalidParsed = $parser->parse("নাম - Bad Num\nফোন - {$invalidRaw}\nঠিকানা - Dhaka");
        $this->assertFalse($invalidParsed['customer']['phone_valid']);
        $this->assertSame($invalidRaw, $invalidParsed['customer']['raw_phone']);
    }

    public function test_voice_recording_restored_with_microphone_self_and_new_labels(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'sales.vbo@rahima.test', '01788440011', 'Sales VBO');

        $resp = $this->actingAs($sales)->get('/erp/orders/create')->assertOk();
        $resp->assertHeader('Permissions-Policy', 'camera=(), microphone=(self), geolocation=()');
        $resp->assertSee('Record voice note');
        $resp->assertSee('Recorded (', false);
        $resp->assertSee('Record again');
        $resp->assertSee('Voice saved');
        $resp->assertDontSee('Voice note ready');
    }

    public function test_internal_notes_staff_chat_send_to_reply_seen_popup_permissions_and_privacy(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createUser(UserRole::SalesManager, 'sales.chat@rahima.test', '01788440021', 'Sales Chat');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.chat@rahima.test', '01788440022', 'Showroom Chat');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.chat@rahima.test', '01788440023', 'Factory Chat');

        $product = ProductCatalog::query()->create([
            'model_code' => 'BO-CHAIR',
            'model_name' => 'Batch O Chair',
            'category' => 'Chair',
            'standard_price' => '15000.00',
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9502',
            'full_name' => 'Demo Chat Buyer',
            'primary_phone' => '01799556677',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $noteService = app(OrderInternalNoteService::class);

        // 1) ShowroomStock order: Factory Manager CANNOT view it, so Factory Manager cannot read or receive notes on it
        $showroomOnlyOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'delivery_location' => 'Dhaka',
            'delivery_charge' => '500',
            'advance_paid' => '0',
            'internal_note' => 'Showroom stock internal message',
            'internal_note_recipient_scope' => 'everyone',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '15000'],
            ],
        ]);
        $this->assertEmpty($noteService->pendingPopupNotesForUser($factory));
        try {
            $noteService->createMessage($showroomOnlyOrder, $factory, 'Unauthorized factory note');
            $this->fail('Factory Manager should not be able to post on ShowroomStock order');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 2) Approved Factory order: send to ONE specific person (Factory Manager only)
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_location' => 'Mirpur Dhaka',
            'delivery_charge' => '500',
            'advance_paid' => '0',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '15000'],
            ],
        ]);
        $order = $workflow->approveOrder($showroom, $order);

        $secretChatMsg = 'CHAT-SECRET-FOR-FACTORY-ONLY-777';
        $msgToFactory = $noteService->createMessage(
            $order,
            $showroom,
            $secretChatMsg,
            null,
            null,
            null,
            'selected',
            [$factory->id]
        );

        // Popup queue: ONLY Factory Manager gets $msgToFactory (NOT sender Showroom, NOT unselected Sales)
        $factoryPopups = $noteService->pendingPopupNotesForUser($factory);
        $this->assertCount(1, $factoryPopups);
        $this->assertSame($msgToFactory->id, $factoryPopups[0]['note_id']);
        $this->assertNotContains($msgToFactory->id, collect($noteService->pendingPopupNotesForUser($showroom))->pluck('note_id')->all());
        $this->assertNotContains($msgToFactory->id, collect($noteService->pendingPopupNotesForUser($sales))->pluck('note_id')->all());

        // Live notifications endpoint returns pending_internal_notes for Factory Manager
        $this->actingAs($factory)
            ->getJson('/erp/notifications/live?init=1')
            ->assertOk()
            ->assertJsonPath('pending_internal_notes.0.note_id', $msgToFactory->id);

        // Orders list shows unread count = 1 for Factory Manager
        $this->actingAs($factory);
        $listComp = Livewire::test(ListOrders::class);
        $listed = $listComp->instance()->getOrders()->firstWhere('id', $order->id);
        $this->assertSame(1, (int) $listed->unread_internal_notes_for_current_user_count);

        // Factory opens Order View -> marks message Seen & clears popup queue
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee($secretChatMsg)
            ->call('startReplyToNote', $msgToFactory->id)
            ->assertSet('replyToNoteId', $msgToFactory->id)
            ->assertSet('newNoteRecipientScope', 'selected')
            ->assertSet('newNoteRecipientIds', [$showroom->id]);

        $this->assertEmpty($noteService->pendingPopupNotesForUser($factory));
        $this->assertNotNull($msgToFactory->recipients()->where('user_id', $factory->id)->first()->seen_at);

        // Reply to several people (Showroom + Sales) -> both get popup, sender Factory does not
        $secretReply = 'CHAT-REPLY-TO-SHOWROOM-AND-SALES-888';
        $replyNote = $noteService->createMessage(
            $order,
            $factory,
            $secretReply,
            null,
            null,
            null,
            'selected',
            [$showroom->id, $sales->id],
            $msgToFactory->id
        );
        $this->assertSame($msgToFactory->id, $replyNote->parent_note_id);
        $this->assertContains($replyNote->id, collect($noteService->pendingPopupNotesForUser($showroom))->pluck('note_id')->all());
        $this->assertContains($replyNote->id, collect($noteService->pendingPopupNotesForUser($sales))->pluck('note_id')->all());
        $this->assertNotContains($replyNote->id, collect($noteService->pendingPopupNotesForUser($factory))->pluck('note_id')->all());

        // Showroom acknowledges popup via endpoint -> cleared from popup queue
        $this->actingAs($showroom)
            ->postJson(route('erp.order-internal-notes.ack', $replyNote))
            ->assertOk();
        $this->assertNotContains($replyNote->id, collect($noteService->pendingPopupNotesForUser($showroom))->pluck('note_id')->all());

        // Short Summary includes messages marked Staff only
        $summary = $order->fresh()->formatShortSummaryText(true);
        $this->assertStringContainsString('Staff only', $summary);
        $this->assertStringContainsString($secretChatMsg, $summary);
        $this->assertStringContainsString($secretReply, $summary);

        // PRIVACY: absent from Invoice, WhatsApp, and public Tracking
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
            'advanceMethodLabel' => null,
            'dueCollected' => 0.0,
            'invoiceDateDhaka' => '28 Dec 2026',
            'approvedAtDhaka' => '28 Dec 2026, 03:00 AM',
            'generatedAtDhaka' => '28 Dec 2026, 03:00 AM',
        ])->render();
        $this->assertStringNotContainsString($secretChatMsg, $invoiceHtml);
        $this->assertStringNotContainsString($secretReply, $invoiceHtml);

        $waMsg = app(WhatsappMessageService::class)->buildMessageForOrder($order, 'invoice');
        $this->assertStringNotContainsString($secretChatMsg, $waMsg);
        $this->assertStringNotContainsString($secretReply, $waMsg);

        $this->get('/t/'.$order->short_code)
            ->assertOk()
            ->assertDontSee($secretChatMsg)
            ->assertDontSee($secretReply);
    }
}
