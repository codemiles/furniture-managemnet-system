<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\PushRetryItem;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\OrderWorkflowService;
use App\Services\SessionRevocationService;
use App\Services\WebPushService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class BatchGWebPushTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchGPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_push_keys_command_prints_three_env_lines_and_missing_keys_never_crash(): void
    {
        $this->artisan('erp:push-keys')
            ->expectsOutputToContain('VAPID_PUBLIC_KEY=')
            ->expectsOutputToContain('VAPID_PRIVATE_KEY=')
            ->expectsOutputToContain('VAPID_SUBJECT=mailto:admin@rahimaenterprise.com')
            ->assertExitCode(0);

        // Missing keys: WebPushService reports not configured & never crashes on notify
        config()->set('webpush.vapid.public_key', '');
        config()->set('webpush.vapid.private_key', '');

        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'sales.nokey@rahima.test', '01788550001', 'Sales NoKey');

        $push = app(WebPushService::class);
        $this->assertFalse($push->isConfigured());

        app(NotificationService::class)->notifyUser($sales, 'Test', 'No keys test', 'order', null, false);
        $this->actingAs($sales)->get('/erp/profile')->assertOk()->assertSee('Push not configured');
    }

    public function test_push_routes_require_login_and_support_multi_device_and_users_device_count(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createUser(UserRole::SalesManager, 'sales.sub@rahima.test', '01788550011', 'Sales Sub');

        // Guest blocked
        $this->post('/erp/push/subscribe', ['endpoint' => 'https://push.example/1'])->assertRedirect();
        $this->post('/erp/push/test')->assertRedirect();

        // User registers 2 phones
        $this->actingAs($sales)->postJson('/erp/push/subscribe', [
            'endpoint' => 'https://fcm.example/device-1',
            'keys' => ['p256dh' => 'key1', 'auth' => 'auth1'],
            'device_name' => 'Redmi Phone',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->actingAs($sales)->postJson('/erp/push/subscribe', [
            'endpoint' => 'https://fcm.example/device-2',
            'keys' => ['p256dh' => 'key2', 'auth' => 'auth2'],
            'device_name' => 'Backup Phone',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(2, PushSubscription::query()->where('user_id', $sales->id)->count());

        // Super admin Users list shows devices with push count = 2
        $this->actingAs($superAdmin);
        Livewire::test(ListUsers::class)
            ->assertSee('devices with push: 2');

        // Unsubscribe removes device 1
        $this->actingAs($sales)->postJson('/erp/push/unsubscribe', [
            'endpoint' => 'https://fcm.example/device-1',
        ])->assertOk();
        $this->assertSame(1, PushSubscription::query()->where('user_id', $sales->id)->count());

        // Deactivating / revoking sessions deletes all remaining push subscriptions
        app(SessionRevocationService::class)->revokeAllForUser($sales);
        $this->assertSame(0, PushSubscription::query()->where('user_id', $sales->id)->count());
    }

    public function test_mocked_push_sender_recipients_expired_cleanup_retry_and_order_safety(): void
    {
        config()->set('webpush.vapid.public_key', 'BNockPublicKeyForTestingOnly1234567890');
        config()->set('webpush.vapid.private_key', 'MockPrivateKeyForTestingOnly1234567890');

        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'sales.push@rahima.test', '01788550021', 'Sales Push');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.push@rahima.test', '01788550022', 'Showroom Push');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.push@rahima.test', '01788550023', 'Factory Push');

        $push = app(WebPushService::class);
        $showroomSub = $push->subscribe($showroom, 'https://fcm.example/show-ok', 'k1', 'a1');
        $expiredSub = $push->subscribe($showroom, 'https://fcm.example/show-gone', 'k2', 'a2');
        $factorySub = $push->subscribe($factory, 'https://fcm.example/fact-fail', 'k3', 'a3');
        $salesSub = $push->subscribe($sales, 'https://fcm.example/sales-ok', 'k4', 'a4');

        $deliveredEndpoints = [];
        $push->setCustomSender(function (PushSubscription $sub, array $payload, array $options) use (&$deliveredEndpoints): array {
            $deliveredEndpoints[] = [
                'endpoint' => $sub->endpoint,
                'payload' => $payload,
                'options' => $options,
            ];

            if ($sub->endpoint === 'https://fcm.example/show-gone') {
                return ['success' => false, 'status_code' => 410, 'error' => 'Gone'];
            }
            if ($sub->endpoint === 'https://fcm.example/fact-fail') {
                throw new RuntimeException('Simulated network timeout');
            }

            return ['success' => true, 'status_code' => 201, 'error' => null];
        });

        // 1) Send to Showroom only -> Sales & Factory do NOT receive it; 410 expired sub is deleted; Urgency=high & TTL=86400
        $stats = $push->sendToUserIdsNow([$showroom->id], [
            'title' => 'New Order',
            'body' => 'INV-5246 · New order waiting',
            'url' => '/erp/orders/1',
            'tag' => 'erp-test-1',
        ]);
        $this->assertSame(1, $stats['sent']);
        $this->assertSame(1, $stats['expired']);
        $this->assertDatabaseMissing('push_subscriptions', ['id' => $expiredSub->id]);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $showroomSub->id]);
        $this->assertNotNull($showroomSub->fresh()->last_success_at);
        $this->assertSame('high', $deliveredEndpoints[0]['options']['urgency']);
        $this->assertSame(86400, $deliveredEndpoints[0]['options']['TTL']);

        // Ensure Sales never received Showroom's push
        $this->assertNotContains('https://fcm.example/sales-ok', array_column($deliveredEndpoints, 'endpoint'));

        // 2) Push failure on Factory queues ONE retry and NEVER breaks an order action
        $product = ProductCatalog::query()->create([
            'model_code' => 'BG-BED',
            'model_name' => 'Batch G Bed',
            'category' => 'Bed',
            'standard_price' => '22000.00',
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9601',
            'full_name' => 'Demo Push Buyer',
            'primary_phone' => '01799667788',
            'created_by_id' => $sales->id,
        ]);

        // Even when Factory's push throws RuntimeException, sendToUserIdsNow catches it and queues retry
        $failStats = $push->sendToUserIdsNow([$factory->id], [
            'title' => 'Order Approved',
            'body' => 'INV-5246 · Start production',
            'url' => '/erp/orders/1',
            'tag' => 'erp-test-2',
        ]);
        $this->assertSame(1, $failStats['failed']);
        $this->assertSame(1, PushRetryItem::query()->where('subscription_id', $factorySub->id)->count());

        // Scheduler retry processes the queued item once and removes it
        PushRetryItem::query()->update(['available_at' => now()->subSecond()]);
        $processed = $push->processRetryQueue();
        $this->assertSame(1, $processed);
        $this->assertSame(0, PushRetryItem::query()->count());

        // Order creation succeeds cleanly even with push errors
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'delivery_charge' => '500',
            'advance_paid' => '0',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '22000'],
            ],
        ]);
        $this->assertNotNull($order->id);

        // Delayed 15s test queues cleanly for Sales
        $this->actingAs($sales)->postJson('/erp/push/test-delayed')->assertOk()->assertJson(['ok' => true, 'queued' => 1]);
        $this->assertSame(1, PushRetryItem::query()->where('subscription_id', $salesSub->id)->count());

        $push->setCustomSender(null);
    }
}
