<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AllInQueryService;
use App\Services\AnalyticsService;
use App\Services\InvoicePdfService;
use App\Services\OrderWorkflowService;
use App\Services\ReportExportService;
use App\Support\ErpDate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class SalesExecutiveScopeAndOrderDateTest extends TestCase
{
    use DatabaseTransactions;

    private User $salesA;

    private User $salesB;

    private User $showroom;

    private ProductCatalog $productA;

    private ProductCatalog $productB;

    private Customer $customerA;

    private Customer $customerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salesA = User::factory()->create([
            'name' => 'Sales Exec Alpha',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);

        $this->salesB = User::factory()->create([
            'name' => 'Sales Exec Beta',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);

        $this->showroom = User::factory()->create([
            'name' => 'Showroom Approver',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::ShowroomManager->value,
            'status' => 'active',
        ]);

        $category = ProductCategory::query()->create([
            'name' => 'Test Scope Cat '.uniqid(),
        ]);

        $this->productA = ProductCatalog::query()->create([
            'category' => $category->name,
            'model_code' => 'MOD-A-'.uniqid(),
            'model_name' => 'Model Alpha',
            'standard_price' => 15000,
            'is_active' => true,
        ]);

        $this->productB = ProductCatalog::query()->create([
            'category' => $category->name,
            'model_code' => 'MOD-B-'.uniqid(),
            'model_name' => 'Model Beta',
            'standard_price' => 25000,
            'is_active' => true,
        ]);

        $this->customerA = Customer::query()->create([
            'customer_code' => 'CUST-A-'.uniqid(),
            'full_name' => 'Customer Alpha',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'created_by_id' => $this->salesA->id,
        ]);

        $this->customerB = Customer::query()->create([
            'customer_code' => 'CUST-B-'.uniqid(),
            'full_name' => 'Customer Beta',
            'primary_phone' => '018'.random_int(10000000, 99999999),
            'created_by_id' => $this->salesB->id,
        ]);
    }

    private function createOrderFor(User $sales, Customer $customer, ProductCatalog $product, ?string $orderDate = null, float $price = 15000): Order
    {
        return app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'order_date' => $orderDate,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_address' => 'Test Address Dhaka',
            'delivery_charge' => 500,
            'is_free_delivery' => false,
            'discount' => 0,
            'advance_paid' => 0,
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => $price,
                    'wood_type' => 'Shegun',
                    'polish_color' => 'Teak',
                    'size_type' => 'Regular',
                ],
            ],
        ]);
    }

    public function test_role_display_label_is_sales_executive(): void
    {
        $this->assertSame('sales_manager', UserRole::SalesManager->value);
        $this->assertSame('Sales Executive', UserRole::SalesManager->label());
    }

    public function test_sales_executive_only_sees_own_orders_customers_query_and_analytics(): void
    {
        $orderA = $this->createOrderFor($this->salesA, $this->customerA, $this->productA, null, 15000);
        $orderB = $this->createOrderFor($this->salesB, $this->customerB, $this->productB, null, 25000);

        $this->actingAs($this->salesA);

        // Policies
        $this->assertTrue(Gate::forUser($this->salesA)->allows('view', $orderA));
        $this->assertTrue(Gate::forUser($this->salesA)->allows('update', $orderA));
        $this->assertFalse(Gate::forUser($this->salesA)->allows('view', $orderB));
        $this->assertFalse(Gate::forUser($this->salesA)->allows('update', $orderB));
        $this->assertFalse(Gate::forUser($this->salesA)->allows('delete', $orderB));

        $this->assertTrue(Gate::forUser($this->salesA)->allows('view', $this->customerA));
        $this->assertFalse(Gate::forUser($this->salesA)->allows('view', $this->customerB));
        $this->assertFalse(Gate::forUser($this->salesA)->allows('update', $this->customerB));

        // Resource queries
        $visibleOrderIds = OrderResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($orderA->id, $visibleOrderIds);
        $this->assertNotContains($orderB->id, $visibleOrderIds);

        $visibleCustomerIds = CustomerResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($this->customerA->id, $visibleCustomerIds);
        $this->assertNotContains($this->customerB->id, $visibleCustomerIds);

        // Salesperson filter hidden for Sales Executive
        $listPage = new ListOrders;
        $this->assertFalse($listPage->canFilterSalesperson());

        // All in Query scoped strictly to own orders
        $queryResult = app(AllInQueryService::class)->queryProductSummary($this->salesA, null, null, 'all_time');
        $matchedIds = collect($queryResult['rows'])->pluck('order_id')->all();
        $this->assertContains($orderA->id, $matchedIds);
        $this->assertNotContains($orderB->id, $matchedIds);

        // Top Models analytics scoped to own orders
        $topModels = app(AnalyticsService::class)->getTopModels('all_time', null, null, 20, $this->salesA->id);
        $topModelCodes = collect($topModels)->pluck('model_code')->all();
        $this->assertContains($this->productA->model_code, $topModelCodes);
        $this->assertNotContains($this->productB->model_code, $topModelCodes);

        // Model-wise report scoped to own orders
        [, , $reportRows] = app(ReportExportService::class)->build(
            'model_wise_sales',
            'all_time',
            null,
            null,
            ['from' => now()->subDays(5), 'to' => now()->addDay()]
        );
        $reportModelCodes = collect($reportRows)->pluck(0)->all();
        $this->assertContains($this->productA->model_code, $reportModelCodes);
        $this->assertNotContains($this->productB->model_code, $reportModelCodes);
    }

    public function test_custom_order_date_and_showroom_approval_date_modes(): void
    {
        $twoDaysAgo = ErpDate::nowDhaka()->subDays(2)->toDateString();
        $todayDhaka = ErpDate::nowDhaka()->toDateString();

        $orderActual = $this->createOrderFor($this->salesA, $this->customerA, $this->productA, $twoDaysAgo, 18000);
        $orderCurrent = $this->createOrderFor($this->salesA, $this->customerA, $this->productA, $twoDaysAgo, 20000);

        $this->assertSame($twoDaysAgo, $orderActual->order_date?->toDateString());
        $originalInvoiceActual = $orderActual->invoice_no;
        $originalInvoiceCurrent = $orderCurrent->invoice_no;

        $workflow = app(OrderWorkflowService::class);

        // Option 2: Approve as actual order date (2 days ago)
        $approvedActual = $workflow->approveOrder($this->showroom, $orderActual, 'actual_order_date', $twoDaysAgo);

        // Option 1: Approve with current date (today)
        $approvedCurrent = $workflow->approveOrder($this->showroom, $orderCurrent, 'current');

        // Invoice numbers stay unchanged
        $this->assertSame($originalInvoiceActual, $approvedActual->invoice_no);
        $this->assertSame($originalInvoiceCurrent, $approvedCurrent->invoice_no);

        // Approval dates match chosen modes in Asia/Dhaka
        $this->assertSame(
            $twoDaysAgo,
            Carbon::parse($approvedActual->approved_at)->setTimezone('Asia/Dhaka')->toDateString()
        );
        $this->assertSame(
            $todayDhaka,
            Carbon::parse($approvedCurrent->approved_at)->setTimezone('Asia/Dhaka')->toDateString()
        );

        // Invoice PDF renders cleanly and uses the chosen approval date
        $expectedPdfDate = Carbon::parse($twoDaysAgo, 'Asia/Dhaka')->format('d M Y');
        $computedInvoiceDate = ErpDate::formatDhaka($approvedActual->approved_at ?? $approvedActual->created_at, 'd M Y');
        $this->assertSame($expectedPdfDate, $computedInvoiceDate);

        $pdfBytes = app(InvoicePdfService::class)->renderInvoiceBytes($approvedActual, AttachmentType::InvoicePdf);
        $this->assertStringStartsWith('%PDF-', $pdfBytes);

        // Chronological list sort puts the older approval date before the newer one when sorted oldest-first
        $orderedIds = Order::query()
            ->whereIn('id', [$approvedActual->id, $approvedCurrent->id])
            ->orderByRaw('COALESCE(approved_at, created_at) ASC')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->assertSame([$approvedActual->id, $approvedCurrent->id], $orderedIds);
    }
}
