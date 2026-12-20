<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\InvoicePdfService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Step26PublicTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function createApprovedOrder(): array
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = User::query()->create([
            'name' => 'Sales Exec',
            'phone' => '01700000010',
            'email' => 'sales.track@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => UserRole::SalesManager,
            'status' => UserStatus::Active,
        ]);
        $sales->syncRoles([UserRole::SalesManager->value]);

        $showroom = User::query()->create([
            'name' => 'Showroom Mgr',
            'phone' => '01700000011',
            'email' => 'showroom.track@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => UserRole::ShowroomManager,
            'status' => UserStatus::Active,
        ]);
        $showroom->syncRoles([UserRole::ShowroomManager->value]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'DIN-301',
            'model_name' => '6-Chair Teak Dining Set',
            'category' => 'Dining Set',
            'standard_price' => '65000.00',
            'default_wood_type' => 'Segun / Teak',
            'default_polish_color' => 'Natural Lacquer',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0001',
            'full_name' => 'Confidential Buyer Name',
            'primary_phone' => '01799887766',
            'street_address' => 'Secret House 42, Road 9',
            'area_thana' => 'Banani',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(14)->toDateString(),
            'discount' => '0',
            'delivery_charge' => '1500.00',
            'advance_paid' => '20000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '65000.00'],
            ],
        ]);

        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);

        return [$order, $customer, $showroom];
    }

    public function test_tier_1_search_masks_internal_statuses_and_never_leaks_private_data(): void
    {
        [$order, $customer] = $this->createApprovedOrder();

        // Search by Customer ID, Invoice No, and Phone
        foreach ([$customer->customer_code, $order->invoice_no, $customer->primary_phone] as $query) {
            $response = $this->get('/track-order?q='.urlencode($query));
            $response->assertOk()
                ->assertSee($order->invoice_no)
                ->assertSee($customer->customer_code)
                ->assertSee('Production Processing')
                ->assertSee('6-Chair Teak Dining Set')
                ->assertDontSee('Confidential Buyer Name')
                ->assertDontSee('01799887766')
                ->assertDontSee('Secret House 42')
                ->assertDontSee('66,500.00')
                ->assertDontSee('20,000.00')
                ->assertDontSee($order->tracking_token)
                ->assertDontSee('Download Invoice');
        }

        // Verify public status masking & plain-language lines across internal statuses
        $order->update(['internal_status' => OrderStatus::CorrectionNeeded]);
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertSee('Production Processing')
            ->assertSee('Your furniture is being made');

        $order->update(['internal_status' => OrderStatus::PolishRunning]);
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertSee('Polish Processing')
            ->assertSee('Your furniture is getting its final finish');

        $order->update(['internal_status' => OrderStatus::ReadyToDelivery]);
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertSee('Ready to Delivery')
            ->assertSee('Your furniture is ready for delivery');

        $order->update(['internal_status' => OrderStatus::Delivered]);
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertSee('Delivered')
            ->assertSee('Delivered — thank you!');

        $order->update(['internal_status' => OrderStatus::ServicingRequired]);
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertSee('Servicing In Progress')
            ->assertSee('Servicing in progress');

        $order->update(['internal_status' => OrderStatus::Cancelled]);
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertSee('Order Cancelled')
            ->assertSee('This order has been cancelled');
    }

    public function test_tier_1_polish_delivery_hints_model_code_contact_not_found_and_multi_order(): void
    {
        [$order, $customer, $showroom] = $this->createApprovedOrder();

        // Expected delivery in 2 days -> shows relative hint, model code, and company contact row
        $twoDays = now('Asia/Dhaka')->addDays(2)->toDateString();
        $order->update(['expected_delivery_date' => $twoDays]);

        $this->get('/track-order?q='.$order->invoice_no)
            ->assertOk()
            ->assertSee('Your furniture is being made')
            ->assertSee('(in 2 days)')
            ->assertSee('DIN-301')
            ->assertSee('6-Chair Teak Dining Set')
            ->assertSee('Questions about your order?')
            ->assertSee('tel:')
            ->assertSee('wa.me/');

        // Past expected delivery date -> shows date only, never "overdue" wording to customers
        $pastDate = now('Asia/Dhaka')->subDays(3)->toDateString();
        $order->update(['expected_delivery_date' => $pastDate]);

        $this->get('/track-order?q='.$order->invoice_no)
            ->assertOk()
            ->assertSee(now('Asia/Dhaka')->subDays(3)->format('j M Y'))
            ->assertDontSee('overdue', false);

        // Not found -> friendly message and input stays filled
        $this->get('/track-order?q=INV-9999')
            ->assertOk()
            ->assertSee("We couldn't find an order with this ID or number. Please check and try again.", false)
            ->assertSee('value="INV-9999"', false);

        // Multi-order phone search -> shows compact picker without leaking customer phone/name/money
        $workflow = app(OrderWorkflowService::class);
        $product = ProductCatalog::query()->firstOrFail();
        $sales = User::query()->where('email', 'sales.track@rahima.test')->firstOrFail();

        $order2 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now('Asia/Dhaka')->toDateString(),
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '65000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order2);
        $order2 = $workflow->approveOrder($showroom, $order2);

        $this->get('/track-order?q='.$customer->primary_phone)
            ->assertOk()
            ->assertSee('2 orders found')
            ->assertSee($order->invoice_no)
            ->assertSee($order2->invoice_no)
            ->assertSee('(today)')
            ->assertDontSee('Confidential Buyer Name')
            ->assertDontSee('01799887766')
            ->assertDontSee('66,500.00');
    }

    public function test_tier_1_search_is_rate_limited_to_10_requests_per_minute_per_ip(): void
    {
        [$order] = $this->createApprovedOrder();

        for ($i = 1; $i <= 10; $i++) {
            $this->get('/track-order?q='.$order->invoice_no)->assertOk();
        }

        $this->get('/track-order?q='.$order->invoice_no)
            ->assertStatus(429)
            ->assertSeeText('Too many tries. Please wait a minute and try again.');
    }

    public function test_tier_2_private_token_shows_financial_card_and_downloads_latest_invoice(): void
    {
        [$order, $customer, $showroom] = $this->createApprovedOrder();

        $this->get('/track-order?t=invalid-token-value')->assertNotFound();
        $this->get('/track-order/invoice?t=invalid-token-value')->assertNotFound();

        $this->get('/track-order?t='.$order->tracking_token)
            ->assertOk()
            ->assertSee($customer->full_name)
            ->assertSee($customer->district)
            ->assertSee('66,500.00')
            ->assertSee('20,000.00')
            ->assertSee('46,500.00')
            ->assertSee('PARTIAL PAID')
            ->assertSee('Download Invoice (PDF)')
            ->assertSee('Chat with Showroom on WhatsApp');

        // Download initial invoice
        $this->get('/track-order/invoice?t='.$order->tracking_token)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // Simulate a newer revised invoice attachment -> latest invoice is served
        $order->update(['revision_no' => 1]);
        $revised = app(InvoicePdfService::class)->generateAndAttach($order, AttachmentType::RevisedInvoicePdf, $showroom);

        $response = $this->get('/track-order/invoice?t='.$order->tracking_token);
        $response->assertOk();
        $this->assertStringContainsString($revised->caption, (string) $response->headers->get('content-disposition'));
    }
}
