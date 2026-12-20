<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\ErpNotificationResource;
use App\Filament\Resources\ErpNotificationResource\Pages\ListErpNotifications;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeliveryRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeUser(UserRole $role, string $suffix): User
    {
        $user = User::query()->create([
            'name' => $role->label().' '.$suffix,
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.$suffix.'.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    private function makeOrder(Customer $customer, User $sales, array $overrides = []): Order
    {
        static $seq = 1;

        return Order::query()->create(array_merge([
            'invoice_no' => 'INV-DR-'.str_pad((string) $seq++, 4, '0', STR_PAD_LEFT),
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'expected_delivery_date' => '2026-12-22',
            'delivery_location' => 'Mirpur, Dhaka',
            'sub_total' => '50000.00',
            'discount' => '0.00',
            'delivery_charge' => '1000.00',
            'grand_total' => '51000.00',
            'advance_paid' => '10000.00',
            'total_paid' => '10000.00',
            'due_amount' => '41000.00',
            'payment_status' => PaymentStatus::PartialPaid,
            'internal_status' => OrderStatus::InProduction,
            'is_payment_verified' => true,
            'approved_at' => now()->subDays(2),
        ], $overrides));
    }

    public function test_delivery_reminders_send_exact_messages_to_correct_roles_without_duplicates(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        // Fix Dhaka clock to 20 Dec 2026, 09:00 Asia/Dhaka
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 9, 0, 0, 'Asia/Dhaka'));

        $sales1 = $this->makeUser(UserRole::SalesManager, 's1');
        $sales2 = $this->makeUser(UserRole::SalesManager, 's2');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'sh');
        $factory = $this->makeUser(UserRole::FactoryManager, 'fc');
        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-7001',
            'full_name' => 'নিখিল চন্দ্র',
            'primary_phone' => '01718829243',
            'created_by_id' => $sales1->id,
        ]);

        // 1. Factory order, In Production, due in 2 days (22 Dec 2026) -> Showroom, Sales1, Factory, SuperAdmin (once)
        $order2DaysFactory = $this->makeOrder($customer, $sales1, [
            'invoice_no' => 'INV-0007',
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::InProduction,
            'expected_delivery_date' => '2026-12-22',
        ]);

        // 2. Factory order, Ready to Deliver, due in 1 day (21 Dec 2026) -> Showroom, Sales2, SuperAdmin (NOT Factory since production done!)
        $order1DayReady = $this->makeOrder($customer, $sales2, [
            'invoice_no' => 'INV-0008',
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::ReadyToDelivery,
            'expected_delivery_date' => '2026-12-21',
        ]);

        // 3. Showroom Stock order, due in 2 days -> Showroom, Sales1, SuperAdmin (NOT Factory!)
        $order2DaysShowroom = $this->makeOrder($customer, $sales1, [
            'invoice_no' => 'INV-0009',
            'fulfillment_source' => FulfillmentSource::ShowroomStock,
            'internal_status' => OrderStatus::ReadyToDelivery,
            'expected_delivery_date' => '2026-12-22',
        ]);

        // 4. Delivered & Cancelled & Other-date orders -> NO reminders
        $delivered = $this->makeOrder($customer, $sales1, [
            'invoice_no' => 'INV-0010',
            'internal_status' => OrderStatus::Delivered,
            'expected_delivery_date' => '2026-12-21',
        ]);
        $cancelled = $this->makeOrder($customer, $sales1, [
            'invoice_no' => 'INV-0011',
            'internal_status' => OrderStatus::Cancelled,
            'expected_delivery_date' => '2026-12-22',
        ]);
        $later = $this->makeOrder($customer, $sales1, [
            'invoice_no' => 'INV-0012',
            'internal_status' => OrderStatus::InProduction,
            'expected_delivery_date' => '2026-12-23',
        ]);

        Artisan::call('erp:delivery-reminders');

        // Verify exact message content & no phone/money leakage
        $n2 = ErpNotification::query()
            ->where('entity_type', 'delivery_reminder')
            ->where('entity_id', $order2DaysFactory->id)
            ->where('recipient_role', UserRole::FactoryManager->value)
            ->first();

        $this->assertNotNull($n2);
        $this->assertSame('2 days left · INV-0007', $n2->title);
        $this->assertSame('নিখিল চন্দ্র · Delivery: 22 Dec 2026 · Status: In Production', $n2->message);
        $this->assertStringNotContainsString('01718829243', $n2->message);
        $this->assertStringNotContainsString('51000', $n2->message);

        $n1 = ErpNotification::query()
            ->where('entity_type', 'delivery_reminder')
            ->where('entity_id', $order1DayReady->id)
            ->where('recipient_role', UserRole::ShowroomManager->value)
            ->first();

        $this->assertNotNull($n1);
        $this->assertSame('Only 1 day left · INV-0008', $n1->title);
        $this->assertSame('নিখিল চন্দ্র · Delivery: tomorrow (21 Dec) · Status: Ready to Deliver', $n1->message);

        // Classification is clock + amber, and tapping opens the order
        $listPage = new ListErpNotifications;
        $this->assertSame(['icon' => 'clock', 'tone' => 'amber'], $listPage->classifyNotification($n1));
        $this->actingAs($showroom);
        $this->assertStringContainsString("/erp/orders/{$order1DayReady->id}", (string) ErpNotificationResource::resolveTargetUrl($n1));

        // Verify recipient counts per role (and SuperAdmin has NO duplicates — 1 per matching order = 3 total)
        $this->assertSame(3, ErpNotification::query()->where('entity_type', 'delivery_reminder')->where('recipient_role', UserRole::ShowroomManager->value)->count());
        $this->assertSame(3, ErpNotification::query()->where('entity_type', 'delivery_reminder')->where('recipient_role', UserRole::SuperAdmin->value)->count());
        $this->assertSame(1, ErpNotification::query()->where('entity_type', 'delivery_reminder')->where('recipient_role', UserRole::FactoryManager->value)->count());
        $this->assertSame(2, ErpNotification::query()->where('entity_type', 'delivery_reminder')->where('recipient_user_id', $sales1->id)->count());
        $this->assertSame(1, ErpNotification::query()->where('entity_type', 'delivery_reminder')->where('recipient_user_id', $sales2->id)->count());

        // Nothing sent for delivered, cancelled, or +3 days orders
        $this->assertSame(0, ErpNotification::query()->whereIn('entity_id', [$delivered->id, $cancelled->id, $later->id])->count());

        // Second run on the same day creates ZERO duplicates
        $countBefore = ErpNotification::query()->count();
        Artisan::call('erp:delivery-reminders');
        $this->assertSame($countBefore, ErpNotification::query()->count());

        // Changing expected_delivery_date (e.g. Edit Approved Order) to 21 Dec sends the new 1-day reminder for the new date
        $order2DaysFactory->update(['expected_delivery_date' => '2026-12-21']);
        Artisan::call('erp:delivery-reminders');

        $newDateReminder = ErpNotification::query()
            ->where('entity_type', 'delivery_reminder')
            ->where('entity_id', $order2DaysFactory->id)
            ->where('title', 'Only 1 day left · INV-0007')
            ->first();
        $this->assertNotNull($newDateReminder);
    }

    public function test_asia_dhaka_midnight_boundary_and_missed_day_never_sends_stale_2_day_reminder(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->makeUser(UserRole::SalesManager, 'tz');
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-7002',
            'full_name' => 'Rahim Uddin',
            'primary_phone' => '01812345678',
            'created_by_id' => $sales->id,
        ]);

        // Order expected on 22 Dec 2026
        $order = $this->makeOrder($customer, $sales, [
            'invoice_no' => 'INV-TZ-01',
            'expected_delivery_date' => '2026-12-22',
        ]);

        // 1. At 19 Dec 23:59 Asia/Dhaka (still 3 days away -> nothing sent)
        Carbon::setTestNow(Carbon::create(2026, 12, 19, 23, 59, 0, 'Asia/Dhaka'));
        Artisan::call('erp:delivery-reminders');
        $this->assertSame(0, ErpNotification::query()->where('entity_type', 'delivery_reminder')->count());

        // 2. Two minutes later: 20 Dec 00:01 Asia/Dhaka (now 2 days away -> sends 2-day reminder!)
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 0, 1, 0, 'Asia/Dhaka'));
        Artisan::call('erp:delivery-reminders');
        $this->assertTrue(
            ErpNotification::query()
                ->where('entity_id', $order->id)
                ->where('title', '2 days left · INV-TZ-01')
                ->exists()
        );

        // 3. Missed-day scenario: another order expected on 22 Dec was NEVER reminded on 20 Dec;
        //    when command runs on 21 Dec (1 day left), it sends ONLY "Only 1 day left" and NEVER "2 days left".
        $missedOrder = $this->makeOrder($customer, $sales, [
            'invoice_no' => 'INV-MISS-01',
            'expected_delivery_date' => '2026-12-22',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 21, 11, 30, 0, 'Asia/Dhaka'));
        Artisan::call('erp:delivery-reminders');

        $titles = ErpNotification::query()
            ->where('entity_id', $missedOrder->id)
            ->pluck('title')
            ->unique()
            ->values()
            ->all();

        $this->assertSame(['Only 1 day left · INV-MISS-01'], $titles);
    }
}
