<?php

namespace Tests\Feature;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Filament\Pages\OverdueOrders;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use App\Support\OrderStatusPresentation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class BatchWOrdersListTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private User $showroom;

    private User $salesA;

    private User $salesB;

    private User $factory;

    private ProductCatalog $product;

    private Customer $customerA;

    private Customer $customerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create([
            'name' => 'BatchW Admin',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SuperAdmin->value,
            'status' => 'active',
        ]);

        $this->showroom = User::factory()->create([
            'name' => 'BatchW Showroom',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::ShowroomManager->value,
            'status' => 'active',
        ]);

        $this->salesA = User::factory()->create([
            'name' => 'BatchW Sales A',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);

        $this->salesB = User::factory()->create([
            'name' => 'BatchW Sales B',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);

        $this->factory = User::factory()->create([
            'name' => 'BatchW Factory',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::FactoryManager->value,
            'status' => 'active',
        ]);

        $category = ProductCategory::query()->create(['name' => 'BatchW Cat '.uniqid()]);
        $this->product = ProductCatalog::query()->create([
            'category' => $category->name,
            'model_code' => 'BW-'.strtoupper(substr(uniqid(), -4)),
            'model_name' => 'BatchW Sofa',
            'standard_price' => 20000,
            'is_active' => true,
        ]);

        $this->customerA = Customer::query()->create([
            'customer_code' => 'CUST-BWA-'.uniqid(),
            'full_name' => 'Customer BW Alpha',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'created_by_id' => $this->salesA->id,
        ]);

        $this->customerB = Customer::query()->create([
            'customer_code' => 'CUST-BWB-'.uniqid(),
            'full_name' => 'Customer BW Beta',
            'primary_phone' => '018'.random_int(10000000, 99999999),
            'created_by_id' => $this->salesB->id,
        ]);
    }

    private function makeOrder(
        User $sales,
        Customer $customer,
        ?string $expectedDeliveryDate,
        bool $approve = true,
        FulfillmentSource $source = FulfillmentSource::Factory,
    ): Order {
        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => $source->value,
            'expected_delivery_date' => $expectedDeliveryDate ?? ErpDate::nowDhaka()->addDays(5)->toDateString(),
            'delivery_charge' => 500,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 1,
                    'unit_price' => 20000,
                ],
            ],
        ]);

        if ($expectedDeliveryDate === null) {
            Order::query()->whereKey($order->id)->update(['expected_delivery_date' => null]);
            $order->refresh();
        }

        if ($approve) {
            $order = $workflow->approveOrder($this->showroom, $order);
        }

        return $order->fresh();
    }

    public function test_nearest_delivery_sort_across_pages_and_same_date_older_first_and_no_date_last(): void
    {
        $today = ErpDate::nowDhaka()->startOfDay();

        // Create 27 active orders to span 2 pages (25 per page)
        // Include: far future (days 3..27), tomorrow, and two orders due today (older first)
        $laterOrders = [];
        for ($d = 27; $d >= 3; $d--) {
            $laterOrders[$d] = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->addDays($d)->toDateString());
        }

        $tomorrow = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->addDay()->toDateString());

        $todayOlder = $this->makeOrder($this->salesA, $this->customerA, $today->toDateString());
        Order::query()->whereKey($todayOlder->id)->update([
            'approved_at' => now()->subHours(5),
            'created_at' => now()->subHours(5),
        ]);

        $todayNewer = $this->makeOrder($this->salesA, $this->customerA, $today->toDateString());
        Order::query()->whereKey($todayNewer->id)->update([
            'approved_at' => now()->subHour(),
            'created_at' => now()->subHour(),
        ]);

        $this->actingAs($this->superAdmin);

        $lw = Livewire::test(ListOrders::class);
        $this->assertSame('active', $lw->get('statusChip'));
        $this->assertSame('delivery_soonest', $lw->get('sort'));

        $page1 = $lw->instance()->getOrders();
        $page1Ids = collect($page1->items())->pluck('id')->all();

        // Page 1 must start with todayOlder, todayNewer, tomorrow, day 3...
        $this->assertSame($todayOlder->id, $page1Ids[0]);
        $this->assertSame($todayNewer->id, $page1Ids[1]);
        $this->assertSame($tomorrow->id, $page1Ids[2]);
        $this->assertSame($laterOrders[3]->id, $page1Ids[3]);
        $this->assertNotContains($laterOrders[27]->id, $page1Ids);

        // Page 2 must contain day 26 & day 27 in chronological order
        $lw->call('nextPage');
        $page2 = $lw->instance()->getOrders();
        $page2Ids = collect($page2->items())->pluck('id')->all();
        $this->assertSame($laterOrders[27]->id, end($page2Ids));

        // Null delivery date helper handling (no date -> grouped under 'No delivery date', not overdue)
        $noDateOrder = new Order(['internal_status' => OrderStatus::OrderApproved, 'expected_delivery_date' => null]);
        $this->assertSame('No delivery date', $lw->instance()->deliveryGroupLabel($noDateOrder));
        $this->assertNull($lw->instance()->deliveryLineText($noDateOrder));
        $this->assertFalse($noDateOrder->isOverdue());
    }

    public function test_overdue_rule_today_tomorrow_yesterday_delivered_late_cancelled_date_changed_and_search(): void
    {
        $today = ErpDate::nowDhaka()->startOfDay();
        $workflow = app(OrderWorkflowService::class);

        $overdueTwoDays = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->subDays(2)->toDateString());
        $overdueYesterday = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->subDay()->toDateString());
        $dueToday = $this->makeOrder($this->salesA, $this->customerA, $today->toDateString());
        $dueTomorrow = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->addDay()->toDateString());

        $deliveredLate = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->subDays(4)->toDateString());
        $deliveredLate->forceFill(['internal_status' => OrderStatus::ReadyToDelivery])->save();
        $workflow->markDelivered($this->showroom, $deliveredLate, [
            'delivery_method' => DeliveryMethod::CustomerPickup->value,
            'due_payment_method' => PaymentMethod::Cash->value,
            'full_due_confirmed' => true,
        ]);

        $cancelledLate = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->subDays(3)->toDateString());
        $workflow->cancelOrder($this->superAdmin, $cancelledLate, 'Test cancel');

        $this->actingAs($this->superAdmin);
        $lw = Livewire::test(ListOrders::class);

        // Active tab has today + tomorrow, NOT overdue/delivered/cancelled
        $activeIds = collect($lw->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertContains($dueToday->id, $activeIds);
        $this->assertContains($dueTomorrow->id, $activeIds);
        $this->assertNotContains($overdueTwoDays->id, $activeIds);
        $this->assertNotContains($overdueYesterday->id, $activeIds);
        $this->assertNotContains($deliveredLate->id, $activeIds);
        $this->assertNotContains($cancelledLate->id, $activeIds);

        // Red overdue bar shown above Active list
        $lw->assertSee('2 overdue orders');

        // Overdue tab shows most late first (2 days late before 1 day late)
        $lw->call('setStatusChip', 'overdue');
        $overdueIds = collect($lw->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertSame([$overdueTwoDays->id, $overdueYesterday->id], $overdueIds);
        $lw->assertSee('2 days late')->assertSee('1 day late');

        // Shared overdue rule matches OverdueOrders page & AnalyticsService
        $this->assertSame(2, app(AnalyticsService::class)->getOverdueOrdersCount());
        $ovdPageData = Livewire::test(OverdueOrders::class)->instance()->overdueData;
        $this->assertSame(2, $ovdPageData['overdue_total']);

        // Overdue order is STILL found by search (even from Active tab) and in All tab
        $lw->call('setStatusChip', 'active')->set('search', $overdueTwoDays->invoice_no);
        $searchIds = collect($lw->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertContains($overdueTwoDays->id, $searchIds);

        $lw->set('search', '')->call('setStatusChip', 'all');
        $allIds = collect($lw->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertContains($overdueTwoDays->id, $allIds);
        $this->assertContains($deliveredLate->id, $allIds);
        $this->assertContains($cancelledLate->id, $allIds);

        // Moving expected_delivery_date forward removes it from Overdue and puts it back in Active automatically
        $overdueYesterday->forceFill(['expected_delivery_date' => $today->copy()->addDays(2)->toDateString()])->save();

        $lw->call('setStatusChip', 'overdue');
        $overdueAfterMove = collect($lw->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertSame([$overdueTwoDays->id], $overdueAfterMove);

        $lw->call('setStatusChip', 'active');
        $activeAfterMove = collect($lw->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertContains($overdueYesterday->id, $activeAfterMove);
    }

    public function test_tab_counts_zero_count_hiding_quality_verified_status_and_role_access(): void
    {
        $today = ErpDate::nowDhaka()->startOfDay();

        $orderA = $this->makeOrder($this->salesA, $this->customerA, $today->copy()->addDay()->toDateString());
        $orderA->forceFill([
            'internal_status' => OrderStatus::ProductionDone,
            'factory_qc_verified_at' => now(),
        ])->save();

        $orderB = $this->makeOrder($this->salesB, $this->customerB, $today->copy()->addDays(2)->toDateString());

        // Quality Verified is part of the status badge, not a separate chip
        $badge = OrderStatusPresentation::forOrder($orderA->fresh());
        $this->assertSame('Quality Verified', $badge['label']);

        // SuperAdmin sees both orders and zero-count tabs (like Cancelled, Delivered) are hidden
        $this->actingAs($this->superAdmin);
        $chips = Livewire::test(ListOrders::class)->instance()->getStatusChips();
        $chipKeys = collect($chips)->pluck('key')->all();
        $this->assertContains('active', $chipKeys);
        $this->assertNotContains('cancelled', $chipKeys);
        $this->assertNotContains('delivered', $chipKeys);
        $this->assertNotContains('overdue', $chipKeys);

        // Sales Executive A sees only own order
        $this->actingAs($this->salesA);
        $salesAIds = collect(Livewire::test(ListOrders::class)->instance()->getOrders()->items())->pluck('id')->all();
        $this->assertContains($orderA->id, $salesAIds);
        $this->assertNotContains($orderB->id, $salesAIds);

        // Factory Manager cannot see money or invoice tabs
        $this->actingAs($this->factory);
        $factoryLw = Livewire::test(ListOrders::class);
        $this->assertFalse($factoryLw->instance()->canSeeMoney());
        $factoryChipKeys = collect($factoryLw->instance()->getStatusChips())->pluck('key')->all();
        $this->assertNotContains('invoice_not_sent', $factoryChipKeys);
        $this->assertNotContains('invoice_sent', $factoryChipKeys);
    }
}
