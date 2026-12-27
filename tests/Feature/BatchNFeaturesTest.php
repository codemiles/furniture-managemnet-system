<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Services\QuickFillParser;
use App\Services\WhatsappMessageService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class BatchNFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchNPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    private function seedProductAndCustomer(User $creator): array
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'BN-SOFA',
            'model_name' => 'Batch N Sofa',
            'category' => 'Sofa',
            'standard_price' => '20000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9401',
            'full_name' => 'Demo Buyer N',
            'primary_phone' => '01799445566',
            'created_by_id' => $creator->id,
        ]);

        return [$product, $customer];
    }

    private function renderInvoiceHtml(Order $order): string
    {
        return view('pdf.invoice', [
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
            'invoiceDateDhaka' => '28 Dec 2026',
            'approvedAtDhaka' => '28 Dec 2026, 03:00 AM',
            'generatedAtDhaka' => '28 Dec 2026, 03:00 AM',
        ])->render();
    }

    public function test_three_delivery_states_in_quick_fill_form_summary_invoice_whatsapp_tracking_and_approved_edit(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.bn@rahima.test', '01788330001', 'Sales BN');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.bn@rahima.test', '01788330002', 'Showroom BN');
        [$product, $customer] = $this->seedProductAndCustomer($sales);

        // Quick Fill: 00 -> Not decided yet (NOT Free); ফ্রি -> Free; 1200 -> Charged
        $parser = app(QuickFillParser::class);
        $qfZero = $parser->parse("নাম - Demo Buyer N\nফোন - 01799445566\nঠিকানা - Dhaka\nপ্রোডাক্ট - BN-SOFA\nপ্রাইস - 20000\nডেলিভারি চার্জ - 00");
        $this->assertFalse($qfZero['is_free_delivery']);
        $this->assertNull($qfZero['delivery_charge']);
        $this->assertSame('Not decided yet', collect($qfZero['preview'])->firstWhere('key', 'delivery_charge')['value']);

        $qfFree = $parser->parse("নাম - Demo Buyer N\nফোন - 01799445566\nঠিকানা - Dhaka\nপ্রোডাক্ট - BN-SOFA\nপ্রাইস - 20000\nডেলিভারি চার্জ - ফ্রি");
        $this->assertTrue($qfFree['is_free_delivery']);
        $this->assertSame('Free', collect($qfFree['preview'])->firstWhere('key', 'delivery_charge')['value']);

        $qfCharged = $parser->parse("নাম - Demo Buyer N\nফোন - 01799445566\nঠিকানা - Dhaka\nপ্রোডাক্ট - BN-SOFA\nপ্রাইস - 20000\nডেলিভারি চার্জ - 1200");
        $this->assertFalse($qfCharged['is_free_delivery']);
        $this->assertSame(1200.0, $qfCharged['delivery_charge']);

        $workflow = app(OrderWorkflowService::class);
        $base = [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_location' => 'Dhaka',
            'advance_paid' => '5000',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000'],
            ],
        ];

        // 1) NOT DECIDED (empty / 0 without is_free_delivery) -> saving allowed, counted as 0
        $notDecided = $workflow->createOrder($sales, array_merge($base, [
            'is_free_delivery' => false,
            'delivery_charge' => '',
        ]));
        $this->assertTrue($notDecided->isDeliveryNotDecided());
        $this->assertFalse($notDecided->isFreeDelivery());
        $this->assertSame('20000.00', $notDecided->grand_total);
        $this->assertStringContainsString('ডেলিভারি চার্জ : Not decided yet', $notDecided->formatShortSummaryText(true));

        $notDecided = $workflow->verifyPayment($showroom, $notDecided);
        $notDecided = $workflow->approveOrder($showroom, $notDecided);

        // Staff Order View shows "Not decided yet"
        $this->actingAs($showroom)->get("/erp/orders/{$notDecided->id}")->assertOk()->assertSee('Not decided yet');

        // Invoice, WhatsApp, and Tracking show NO delivery charge line or text at all for NOT DECIDED
        $invNotDecided = $this->renderInvoiceHtml($notDecided);
        $this->assertStringNotContainsString('Delivery Charge', $invNotDecided);
        $this->assertStringNotContainsString('Not decided', $invNotDecided);

        $waMsg = app(WhatsappMessageService::class)->buildMessageForOrder($notDecided, 'invoice');
        $this->assertStringNotContainsString('ডেলিভারি চার্জ', $waMsg);
        $this->assertStringNotContainsString('Not decided', $waMsg);

        $this->get('/t/'.$notDecided->short_code)
            ->assertOk()
            ->assertDontSee('Delivery Charge')
            ->assertDontSee('Not decided');

        // 2) Staff sets delivery charge later on approved order -> Total and Due update!
        $updatedCharged = $workflow->editApprovedOrder($showroom, $notDecided, [
            'change_reason' => 'Confirmed truck delivery charge',
            'expected_delivery_date' => $notDecided->expected_delivery_date->toDateString(),
            'is_free_delivery' => false,
            'delivery_charge' => '1500',
        ]);
        $this->assertSame('charged', $updatedCharged->deliveryChargeState());
        $this->assertSame('21500.00', $updatedCharged->grand_total);
        $this->assertSame('16500.00', $updatedCharged->due_amount);
        $this->assertStringContainsString('Delivery Charge', $this->renderInvoiceHtml($updatedCharged));
        $this->assertStringContainsString('1,500', $this->renderInvoiceHtml($updatedCharged));

        // 3) FREE (explicitly ticked) -> shows "Free" on Short Summary, Order View, and Invoice
        $freeOrder = $workflow->createOrder($sales, array_merge($base, [
            'is_free_delivery' => true,
            'delivery_charge' => '0',
        ]));
        $this->assertTrue($freeOrder->isFreeDelivery());
        $this->assertStringContainsString('ডেলিভারি চার্জ : Free', $freeOrder->formatShortSummaryText(true));
        $invFree = $this->renderInvoiceHtml($freeOrder);
        $this->assertStringContainsString('Delivery Charge', $invFree);
        $this->assertStringContainsString('Free', $invFree);
    }

    public function test_voice_recording_ui_removed_microphone_blocked_and_old_voice_notes_still_playable(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.novoice@rahima.test', '01788330011', 'Sales NoVoice');
        [$product, $customer] = $this->seedProductAndCustomer($sales);

        // Create Order page: Permissions-Policy blocks microphone and no Record voice UI
        $createResp = $this->actingAs($sales)->get('/erp/orders/create')->assertOk();
        $this->assertStringContainsString('microphone=()', (string) $createResp->headers->get('Permissions-Policy'));
        $createResp->assertDontSee('Record voice note');
        $createResp->assertDontSee('erp-voice-recorder');

        // Existing order with already-saved voice note stays playable in Order View without recording UI
        Storage::disk('local')->put('voice-notes/legacy-note.webm', "\x1A\x45\xDF\xA3".str_repeat("\x00", 64));
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'delivery_charge' => '0',
            'advance_paid' => '0',
            'internal_voice_note_path' => 'voice-notes/legacy-note.webm',
            'internal_voice_note_mime' => 'audio/webm',
            'internal_voice_note_duration_seconds' => 12,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000'],
            ],
        ]);

        $viewResp = $this->actingAs($sales)->get("/erp/orders/{$order->id}")->assertOk();
        $viewResp->assertDontSee('Record voice');
        $viewResp->assertSee('<audio', false);
        $this->actingAs($sales)->get(route('erp.orders.voice-note', $order))->assertOk();
    }

    public function test_factory_qc_verify_requires_photo_or_note_allows_both_and_hides_from_customer_outputs(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.qc@rahima.test', '01788330021', 'Sales QC');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.qc@rahima.test', '01788330022', 'Showroom QC');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.qc@rahima.test', '01788330023', 'Factory QC');
        [$product, $customer] = $this->seedProductAndCustomer($sales);

        $workflow = app(OrderWorkflowService::class);
        $makeInProdOrder = function () use ($workflow, $sales, $showroom, $product, $customer): Order {
            $o = $workflow->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'delivery_location' => 'Dhaka',
                'delivery_charge' => '500',
                'advance_paid' => '0',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000'],
                ],
            ]);
            $o = $workflow->approveOrder($showroom, $o);
            $o->forceFill(['factory_understood_at' => now(), 'internal_status' => OrderStatus::InProduction])->save();

            return $o->fresh();
        };

        // 1) Neither photo nor note -> blocked with clear message
        $orderNeither = $makeInProdOrder();
        try {
            $workflow->markProductionDone($factory, $orderNeither, [], true, null, null, requireQcEvidence: true);
            $this->fail('Expected InvalidArgumentException when neither photo nor note provided.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('photo or enter a note', $e->getMessage());
        }

        // 2) Note only -> succeeds
        $secretQcNote = 'QC-STAFF-ONLY-NOTE-PHOTO-ALREADY-SENT';
        $orderNoteOnly = $workflow->markProductionDone($factory, $orderNeither, [], true, null, $secretQcNote, requireQcEvidence: true);
        $this->assertSame($secretQcNote, $orderNoteOnly->factory_qc_note);
        $this->assertNotNull($orderNoteOnly->factory_qc_verified_at);
        $this->assertStringContainsString($secretQcNote, (string) $orderNoteOnly->statusHistory()->first()?->remarks);

        // Shown in Order View for staff, NEVER on Invoice / WhatsApp / Tracking
        $this->actingAs($showroom)->get("/erp/orders/{$orderNoteOnly->id}")->assertOk()->assertSee($secretQcNote);
        $this->assertStringNotContainsString($secretQcNote, $this->renderInvoiceHtml($orderNoteOnly));
        $this->assertStringNotContainsString($secretQcNote, app(WhatsappMessageService::class)->buildMessageForOrder($orderNoteOnly, 'invoice'));
        $this->get('/t/'.$orderNoteOnly->short_code)->assertOk()->assertDontSee($secretQcNote);

        // 3) Photo only -> succeeds
        Storage::disk('local')->put('order-attachments/qc-prod-1.jpg', 'fake-jpg');
        $orderPhotoOnly = $workflow->markProductionDone($factory, $makeInProdOrder(), [], true, 'order-attachments/qc-prod-1.jpg', null, requireQcEvidence: true);
        $this->assertSame('order-attachments/qc-prod-1.jpg', $orderPhotoOnly->factory_qc_photo_path);
        $this->assertNull($orderPhotoOnly->factory_qc_note);

        // 4) Both photo and note -> succeeds
        Storage::disk('local')->put('order-attachments/qc-prod-2.jpg', 'fake-jpg');
        $orderBoth = $workflow->markProductionDone($factory, $makeInProdOrder(), [], true, 'order-attachments/qc-prod-2.jpg', 'Checked joints and polish', requireQcEvidence: true);
        $this->assertSame('order-attachments/qc-prod-2.jpg', $orderBoth->factory_qc_photo_path);
        $this->assertSame('Checked joints and polish', $orderBoth->factory_qc_note);
    }
}
