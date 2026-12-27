<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class BatchMInvoiceStart5246Test extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchMPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_invoice_start_5246_preserves_existing_orders_never_reuses_and_works_everywhere(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createUser(UserRole::SalesManager, 'sales.bm@rahima.test', '01788220001', 'Sales BM');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.bm@rahima.test', '01788220002', 'Showroom BM');

        $product = ProductCatalog::query()->create([
            'model_code' => 'BM-5246',
            'model_name' => 'Batch M Bed',
            'category' => 'Bed',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9301',
            'full_name' => 'Demo Customer M',
            'primary_phone' => '01799223344',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $basePayload = [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_location' => 'Mirpur, Dhaka',
            'delivery_charge' => '1000',
            'advance_paid' => '5000',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000'],
            ],
        ];

        // Existing order keeps its original number (INV-0001)
        $existingOrder = $workflow->createOrder($sales, $basePayload);
        $this->assertSame('INV-0001', $existingOrder->invoice_no);

        // Dry-run changes nothing
        $this->artisan('erp:set-invoice-start', ['start' => 5246, '--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN] Would set invoice_no counter to 5245. Next invoice would be: INV-5246')
            ->assertExitCode(0);

        // Without --confirm refuses and changes nothing
        $this->artisan('erp:set-invoice-start', ['start' => 5246])
            ->assertExitCode(1);

        // Apply with --confirm
        $this->artisan('erp:set-invoice-start', ['start' => 5246, '--confirm' => true])
            ->expectsOutputToContain('INV-5246')
            ->assertExitCode(0);

        // Existing order is completely unchanged
        $this->assertSame('INV-0001', $existingOrder->fresh()->invoice_no);

        // Next two orders get INV-5246 and INV-5247 (unique sequential numbers)
        $order5246 = $workflow->createOrder($sales, $basePayload);
        $order5247 = $workflow->createOrder($sales, $basePayload);
        $this->assertSame('INV-5246', $order5246->invoice_no);
        $this->assertSame('INV-5247', $order5247->invoice_no);

        // Approve INV-5246 so we can verify PDF, WhatsApp, tracking, and search
        $order5246 = $workflow->verifyPayment($showroom, $order5246);
        $order5246 = $workflow->approveOrder($showroom, $order5246);

        // 1) Invoice HTML contains INV-5246
        $invoiceHtml = view('pdf.invoice', [
            'order' => $order5246->fresh(['customer', 'items.product', 'paymentTransactions', 'salesManager']),
            'isDraft' => false,
            'forPrint' => false,
            'company' => config('company'),
            'terms' => [],
            'documentTitle' => 'INVOICE',
            'displayInvoiceNo' => $order5246->invoice_no,
            'attachmentType' => AttachmentType::InvoicePdf,
            'trackingUrl' => url('/t/'.$order5246->short_code),
            'qrDataUri' => null,
            'logoDataUri' => null,
            'logoSource' => 'none',
            'advanceMethodLabel' => 'bKash',
            'dueCollected' => 0.0,
            'invoiceDateDhaka' => '28 Dec 2026',
            'approvedAtDhaka' => '28 Dec 2026, 02:00 AM',
            'generatedAtDhaka' => '28 Dec 2026, 02:00 AM',
        ])->render();
        $this->assertStringContainsString('INV-5246', $invoiceHtml);

        // 2) WhatsApp message contains INV-5246
        $waMsg = app(WhatsappMessageService::class)->buildMessageForOrder($order5246, 'invoice');
        $this->assertStringContainsString('INV-5246', $waMsg);

        // 3) Public tracking (/t/{short_code}) shows INV-5246
        $this->get('/t/'.$order5246->short_code)
            ->assertOk()
            ->assertSee('INV-5246');

        // 4) Orders list search finds INV-5246
        $this->actingAs($showroom);
        $listComp = Livewire::test(ListOrders::class)
            ->set('search', 'INV-5246');
        $found = $listComp->instance()->getOrders();
        $this->assertSame(1, $found->total());
        $this->assertSame('INV-5246', $found->first()->invoice_no);

        // 5) Cancel INV-5246 & soft-delete INV-5247 -> neither number is ever reused, and command refuses <= 5247
        $workflow->cancelOrder($showroom, $order5246, 'Customer cancelled', false);
        $workflow->softDeleteOrderBySuperAdmin($superAdmin, $order5247, 'Duplicate entry', 'INV-5247');

        $this->artisan('erp:set-invoice-start', ['start' => 5247, '--confirm' => true])
            ->assertExitCode(1);

        $order5248 = $workflow->createOrder($sales, $basePayload);
        $this->assertSame('INV-5248', $order5248->invoice_no);

        // 6) Quick Fill order follows the exact same sequence -> INV-5249
        $this->actingAs($sales);
        $qfText = "নাম - Demo Customer M\nফোন - 01799223344\nঠিকানা - Mirpur Dhaka\nপ্রোডাক্ট - BM-5246\nপ্রাইস - 25000\nডেলিভারি চার্জ - 1000\nএডভান্স - 5000 বিকাশ";
        Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal')
            ->set('quickFillRawText', $qfText)
            ->call('parseQuickFill')
            ->call('applyQuickFill')
            ->set('data.fulfillment_source', FulfillmentSource::Factory->value)
            ->set('data.expected_delivery_date', now()->addDays(6)->toDateString())
            ->call('create')
            ->assertHasNoFormErrors();

        $qfOrder = Order::query()->latest('id')->firstOrFail();
        $this->assertSame('INV-5249', $qfOrder->invoice_no);
    }
}
