<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPushService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BatchSPushReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $phone): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label().' S',
            'phone' => $phone,
            'email' => $role->value.'.s.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_push_status_endpoint_test_errors_only_delete_on_404_410_and_push_status_command(): void
    {
        $user = $this->createUser(UserRole::ShowroomManager, '01755443322');

        config()->set('webpush.vapid.public_key', 'SECRET_PUBLIC_VAPID_KEY_NEVER_PRINT_12345');
        config()->set('webpush.vapid.private_key', 'SECRET_PRIVATE_VAPID_KEY_NEVER_PRINT_67890');
        config()->set('webpush.vapid.subject', 'mailto:admin@rahimaenterprise.com');

        $endpoint = 'https://fcm.googleapis.com/fcm/send/secret-device-token-xyz987';

        // 1. Guest blocked
        $this->postJson('/erp/push/status', ['endpoint' => $endpoint])->assertUnauthorized();

        // 2. Before saving: status confirms saved = false, and BOTH test buttons refuse cleanly
        $this->actingAs($user)
            ->postJson('/erp/push/status', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['ok' => true, 'configured' => true, 'saved' => false, 'device_count' => 0]);

        $this->actingAs($user)
            ->postJson('/erp/push/test', ['endpoint' => $endpoint])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'code' => 'NOT_SAVED']);

        $this->actingAs($user)
            ->postJson('/erp/push/test-delayed', ['endpoint' => $endpoint])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'code' => 'NOT_SAVED']);

        // 3. Subscribe device -> status now confirms saved = true
        $this->actingAs($user)
            ->postJson('/erp/push/subscribe', [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'test-p256dh', 'auth' => 'test-auth'],
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->actingAs($user)
            ->postJson('/erp/push/status', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['ok' => true, 'configured' => true, 'saved' => true, 'device_count' => 1]);

        $push = app(WebPushService::class);

        try {
            // 4. Push service returns HTTP 403 (e.g. VAPID key mismatch) -> reports real HTTP 403, does NOT delete subscription
            $push->setCustomSender(static fn (): array => [
                'success' => false,
                'status_code' => 403,
                'error' => 'VAPID public key mismatch',
            ]);

            $this->actingAs($user)
                ->postJson('/erp/push/test', ['endpoint' => $endpoint])
                ->assertStatus(422)
                ->assertJson(['ok' => false, 'status_code' => 403, 'expired' => false]);

            $this->assertSame(1, PushSubscription::query()->where('user_id', $user->id)->count());

            // 5. Push service returns HTTP 201 -> returns Sent and records last_success_at
            $push->setCustomSender(static fn (): array => [
                'success' => true,
                'status_code' => 201,
                'error' => null,
            ]);

            $this->actingAs($user)
                ->postJson('/erp/push/test', ['endpoint' => $endpoint])
                ->assertOk()
                ->assertJson(['ok' => true, 'sent' => 1, 'message' => 'Sent']);

            // Delayed test works when device is saved
            $this->actingAs($user)
                ->postJson('/erp/push/test-delayed', ['endpoint' => $endpoint])
                ->assertOk()
                ->assertJson(['ok' => true, 'queued' => 1]);

            // 6. erp:push-status prints diagnostics and NEVER leaks keys, endpoints, or phone numbers
            $exit = Artisan::call('erp:push-status');
            $out = Artisan::output();
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('VAPID keys configured   : yes', $out);
            $this->assertStringContainsString('Push tables exist       : yes', $out);
            $this->assertStringContainsString('Required PHP extensions : yes', $out);
            $this->assertStringContainsString('showroom_manager', $out);
            $this->assertStringNotContainsString('SECRET_PUBLIC_VAPID_KEY_NEVER_PRINT_12345', $out);
            $this->assertStringNotContainsString('SECRET_PRIVATE_VAPID_KEY_NEVER_PRINT_67890', $out);
            $this->assertStringNotContainsString('secret-device-token-xyz987', $out);
            $this->assertStringNotContainsString('01755443322', $out);

            // 7. Push service returns HTTP 410 -> ONLY 404/410 deletes the subscription
            $push->setCustomSender(static fn (): array => [
                'success' => false,
                'status_code' => 410,
                'error' => 'Gone',
            ]);

            $this->actingAs($user)
                ->postJson('/erp/push/test', ['endpoint' => $endpoint])
                ->assertStatus(422)
                ->assertJson(['ok' => false, 'status_code' => 410, 'expired' => true]);

            $this->assertSame(0, PushSubscription::query()->where('user_id', $user->id)->count());

            // 8. Profile page includes Reconnect button and Not connected state
            $this->actingAs($user)
                ->get('/erp/profile')
                ->assertOk()
                ->assertSee('Reconnect')
                ->assertSee('Not connected');
        } finally {
            $push->setCustomSender(null);
        }
    }
}
