<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Services\QuickFillParser;
use App\Services\WhatsappMessageService;
use App\Support\OrderStatusPresentation;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class BatchLFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchLPass88'),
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
            'model_code' => 'BL-SOFA',
            'model_name' => 'Batch L Sofa',
            'category' => 'Sofa',
            'standard_price' => '20000.00',
            'thumbnail_url' => 'catalog-thumbnails/bl-sofa.jpg',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9101',
            'full_name' => 'Demo Buyer',
            'primary_phone' => '01799887766',
            'created_by_id' => $creator->id,
        ]);

        return [$product, $customer];
    }

    public function test_status_labels_icons_factory_visibility_and_order_taken_by_filter(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $salesA = $this->createUser(UserRole::SalesManager, 'salesa.bl@rahima.test', '01788001101', 'Staff Alpha');
        $salesB = $this->createUser(UserRole::SalesManager, 'salesb.bl@rahima.test', '01788001102', 'Staff Beta');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.bl@rahima.test', '01788001103', 'Showroom Lead');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.bl@rahima.test', '01788001104', 'Factory Lead');

        [$product, $customer] = $this->seedProductAndCustomer($salesA);
        $workflow = app(OrderWorkflowService::class);

        $payload = [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => 'Demo Location',
            'delivery_charge' => '1000',
            'advance_paid' => '2000',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000'],
            ],
        ];

        $order1 = $workflow->createOrder($salesA, $payload);
        $order2 = $workflow->createOrder($salesB, $payload);

        // Pending Approval
        $this->assertSame('Pending Approval', OrderStatusPresentation::forOrder($order1)['label']);

        // Verify payment & Approve -> Order Approved
        $order1 = $workflow->verifyPayment($showroom, $order1);
        $order2 = $workflow->verifyPayment($showroom, $order2);
        $order1 = $workflow->approveOrder($showroom, $order1);
        $order2 = $workflow->approveOrder($showroom, $order2);
        $this->assertSame('Order Approved', OrderStatusPresentation::forOrder($order1)['label']);

        // Factory marks Understood -> label replaces Order Approved with Understood (check icon)
        $order1->forceFill(['factory_understood_at' => now(), 'factory_understood_by_id' => $factory->id])->save();
        $badgeUnderstood = OrderStatusPresentation::forOrder($order1->fresh());
        $this->assertSame('Understood', $badgeUnderstood['label']);
        $this->assertSame('check', $badgeUnderstood['icon']);

        // Production Started -> Ready to Deliver -> Delivered
        $order1->forceFill(['internal_status' => OrderStatus::InProduction])->save();
        $this->assertSame('Production Started', OrderStatusPresentation::forOrder($order1->fresh())['label']);

        $order2->forceFill(['internal_status' => OrderStatus::ReadyToDelivery])->save();
        $this->assertSame('Ready to Deliver', OrderStatusPresentation::forOrder($order2->fresh())['label']);

        // Factory Manager sees later steps with orders in Orders list + tabs with counts (zero-count tabs hidden except Active)
        $this->actingAs($factory);
        $factoryList = Livewire::test(ListOrders::class);
        $factoryChips = collect($factoryList->instance()->getStatusChips())->keyBy('key');
        $this->assertTrue($factoryChips->has('active'));
        $this->assertTrue($factoryChips->has('in_production'));
        $this->assertTrue($factoryChips->has('ready'));
        $this->assertFalse($factoryChips->has('understood'));
        $this->assertFalse($factoryChips->has('delivered'));
        $this->assertSame(1, $factoryChips['in_production']['count']);
        $this->assertSame(1, $factoryChips['ready']['count']);

        // Order taken by filter with counts per person
        $this->actingAs($showroom);
        $showroomList = Livewire::test(ListOrders::class);
        $options = collect($showroomList->instance()->getSalespersonOptions())->keyBy('id');
        $this->assertSame(1, $options[$salesA->id]['count']);
        $this->assertSame(1, $options[$salesB->id]['count']);

        $showroomList->set('salespersonFilter', (string) $salesA->id);
        $filtered = $showroomList->instance()->getOrders();
        $this->assertSame(1, $filtered->total());
        $this->assertSame($order1->id, $filtered->first()->id);
    }

    public function test_free_delivery_quick_fill_extra_notes_advance_method_and_staff_only_internal_note(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.qf@rahima.test', '01788002201', 'Sales QF');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.qf@rahima.test', '01788002202', 'Showroom QF');
        [$product, $customer] = $this->seedProductAndCustomer($sales);

        // Quick Fill: ফ্রি delivery charge -> Free, plus unmatched extra lines (Batch N: 00 is Not decided)
        $raw = "নাম - Demo Buyer\nফোন - 01799887766\nঠিকানা - Mirpur Dhaka\nপ্রোডাক্ট - BL-SOFA\nপ্রাইস - 20000\nডেলিভারি চার্জ - ফ্রি\nএডভান্স - 5000 বিকাশ\nবিকাল ৪টার আগে কল করে আসবেন\n৫ তলায় লিফট আছে";
        $parsed = app(QuickFillParser::class)->parse($raw);

        $this->assertTrue($parsed['is_free_delivery']);
        $this->assertSame(0.0, $parsed['delivery_charge']);
        $deliveryRow = collect($parsed['preview'])->firstWhere('key', 'delivery_charge');
        $this->assertSame('Free', $deliveryRow['value']);
        $this->assertNotEmpty($parsed['unmatched_lines']);
        $extraNotes = implode("\n", $parsed['unmatched_lines']);
        $this->assertStringContainsString('বিকাল ৪টার আগে কল করে আসবেন', $extraNotes);
        $this->assertStringContainsString('৫ তলায় লিফট আছে', $extraNotes);

        $secretInternalNote = 'STAFF-ONLY-SECRET-NOTE-9988';

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Mirpur Dhaka',
            'is_free_delivery' => true,
            'delivery_charge' => '0',
            'advance_paid' => '5000',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'quick_fill_extra_notes' => $extraNotes,
            'internal_note' => $secretInternalNote,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '20000'],
            ],
        ]);
        $order = app(OrderWorkflowService::class)->verifyPayment($showroom, $order);
        $order = app(OrderWorkflowService::class)->approveOrder($showroom, $order);

        $this->assertTrue($order->isFreeDelivery());

        // Short Summary: Free delivery, advance payment method, Quick Fill extra text, and Staff only internal note
        $summary = $order->formatShortSummaryText(true);
        $this->assertStringContainsString('ডেলিভারি চার্জ : Free', $summary);
        $this->assertStringContainsString('এডভান্স : 5,000 টাকা (bKash)', $summary);
        $this->assertStringContainsString('বিকাল ৪টার আগে কল করে আসবেন', $summary);
        $this->assertStringContainsString('৫ তলায় লিফট আছে', $summary);
        $this->assertStringContainsString('Staff only', $summary);
        $this->assertStringContainsString($secretInternalNote, $summary);

        // Customer-facing outputs MUST NEVER contain internal_note:
        // 1) Invoice HTML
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
            'advanceMethodLabel' => 'bKash',
            'dueCollected' => 0.0,
            'invoiceDateDhaka' => '27 Dec 2026',
            'approvedAtDhaka' => '27 Dec 2026, 10:00 PM',
            'generatedAtDhaka' => '27 Dec 2026, 10:00 PM',
        ])->render();
        $this->assertStringContainsString('Free', $invoiceHtml);
        $this->assertStringNotContainsString($secretInternalNote, $invoiceHtml);

        // 2) WhatsApp messages (all templates)
        $waService = app(WhatsappMessageService::class);
        foreach (['order_confirmed', 'ready_for_delivery', 'delivered_all_paid'] as $tpl) {
            $msg = $waService->buildMessageForOrder($order, $tpl);
            $this->assertStringNotContainsString($secretInternalNote, $msg);
        }

        // 3) Public tracking page (/t/{short_code})
        $trackResp = $this->get('/t/'.$order->short_code);
        $trackResp->assertOk();
        $trackResp->assertDontSee($secretInternalNote);
    }

    public function test_product_sample_and_colour_sample_separate_and_order_view_image_priority(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.img@rahima.test', '01788003301', 'Sales IMG');
        [$product, $customer] = $this->seedProductAndCustomer($sales);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_location' => 'Dhaka',
            'delivery_charge' => '500',
            'advance_paid' => '0',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => '20000',
                    'color_photos' => ['order-attachments/colour-only.jpg'],
                ],
            ],
        ]);

        $item = $order->items()->with(['attachments', 'product'])->firstOrFail();
        $this->actingAs($sales);
        $viewPage = new ViewOrder;

        // Only Colour Sample exists -> main image MUST be catalog model thumbnail, NEVER Colour Sample
        $thumbWithColorOnly = $viewPage->itemThumbnailUrl($item);
        $this->assertSame('/storage/catalog-thumbnails/bl-sofa.jpg', $thumbWithColorOnly);

        // Add Product Sample -> main image MUST now be Product Sample
        $prodAtt = OrderAttachment::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'attachment_type' => AttachmentType::ProductSamplePhoto,
            'file_url' => 'order-attachments/product-sample.jpg',
            'uploaded_by_id' => $sales->id,
        ]);

        $item->refresh()->load(['attachments', 'product']);
        $thumbWithProductSample = $viewPage->itemThumbnailUrl($item);
        $this->assertStringContainsString('/erp/attachments/'.$prodAtt->id, (string) $thumbWithProductSample);
    }
}
