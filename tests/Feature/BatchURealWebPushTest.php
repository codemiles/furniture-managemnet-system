<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPushService;
use Base64Url\Base64Url;
use Database\Seeders\RoleAndAdminSeeder;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BatchURealWebPushTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Generate a real P-256 EC keypair (public uncompressed 65-byte base64url + private 32-byte base64url).
     *
     * @return array{public: string, private: string}
     */
    private function generateRealP256KeyPair(): array
    {
        $options = [
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ];
        $phpDir = dirname(PHP_BINARY);
        foreach ([$phpDir.'/extras/ssl/openssl.cnf', $phpDir.'/openssl.cnf'] as $cnf) {
            if (is_file($cnf)) {
                $options['config'] = $cnf;
                break;
            }
        }

        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key, 'OpenSSL P-256 key generation must succeed');
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT);

        return [
            'public' => Base64Url::encode("\x04".$x.$y),
            'private' => Base64Url::encode($d),
        ];
    }

    public function test_real_webpush_object_encrypts_signs_vapid_headers_and_handles_201_500_410(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => 'Real Push Tester',
            'phone' => '01766554433',
            'email' => 'real.push.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => UserRole::SuperAdmin,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([UserRole::SuperAdmin->value]);

        // Generate REAL VAPID keys via erp:push-keys command
        $exit = Artisan::call('erp:push-keys');
        $this->assertSame(0, $exit);
        $out = Artisan::output();
        preg_match('/VAPID_PUBLIC_KEY=(\S+)/', $out, $mPub);
        preg_match('/VAPID_PRIVATE_KEY=(\S+)/', $out, $mPriv);
        $this->assertNotEmpty($mPub[1] ?? '');
        $this->assertNotEmpty($mPriv[1] ?? '');

        config()->set('webpush.vapid.public_key', $mPub[1]);
        config()->set('webpush.vapid.private_key', $mPriv[1]);
        config()->set('webpush.vapid.subject', 'mailto:admin@rahimaenterprise.com');
        config()->set('webpush.ttl', 86400);
        config()->set('webpush.urgency', 'high');
        config()->set('webpush.timeout', 5);

        // Real browser-format P-256 subscription keys
        $clientKeys = $this->generateRealP256KeyPair();
        $authSecret = Base64Url::encode(random_bytes(16));
        $endpoint = 'https://fcm.googleapis.com/fcm/send/real-format-sub-token-001';

        $this->actingAs($user)
            ->postJson('/erp/push/subscribe', [
                'endpoint' => $endpoint,
                'keys' => [
                    'p256dh' => $clientKeys['public'],
                    'auth' => $authSecret,
                ],
                'content_encoding' => 'aes128gcm',
            ])
            ->assertOk();

        // Fake ONLY the HTTP transport (201, 500, 410) — the REAL Minishlink\WebPush\WebPush runs!
        $history = [];
        $mock = new MockHandler([
            new Response(201, [], ''),
            new Response(500, [], 'Internal Push Error'),
            new Response(410, [], 'Gone'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new Client(['handler' => $stack, 'timeout' => 5]);

        $push = app(WebPushService::class);
        $push->setCustomSender(null);
        $push->setHttpClient($guzzle);

        try {
            // 1. HTTP 201 -> succeeds, sends encrypted body + VAPID Authorization + TTL 86400 + Urgency high
            $this->actingAs($user)
                ->postJson('/erp/push/test', ['endpoint' => $endpoint])
                ->assertOk()
                ->assertJson(['ok' => true, 'sent' => 1, 'message' => 'Sent']);

            $this->assertCount(1, $history);
            $req = $history[0]['request'];
            $this->assertSame('86400', $req->getHeaderLine('TTL'));
            $this->assertSame('high', $req->getHeaderLine('Urgency'));
            $this->assertSame('aes128gcm', $req->getHeaderLine('Content-Encoding'));
            $this->assertStringStartsWith('vapid t=', $req->getHeaderLine('Authorization'));
            $this->assertStringContainsString('k='.$mPub[1], $req->getHeaderLine('Authorization'));

            $encryptedBody = (string) $req->getBody();
            $this->assertNotEmpty($encryptedBody);
            $this->assertStringNotContainsString('Test Notification', $encryptedBody);

            // 2. HTTP 500 -> returns short friendly message (no file path), does NOT delete subscription
            $res500 = $this->actingAs($user)
                ->postJson('/erp/push/test', ['endpoint' => $endpoint])
                ->assertStatus(422)
                ->assertJson([
                    'ok' => false,
                    'status_code' => 500,
                    'expired' => false,
                    'message' => 'Could not send. Please try again.',
                ]);
            $this->assertStringNotContainsString('.php', (string) $res500->json('message'));
            $this->assertSame(1, PushSubscription::query()->where('user_id', $user->id)->count());

            // 3. HTTP 410 -> deletes subscription and asks user to reconnect
            $this->actingAs($user)
                ->postJson('/erp/push/test', ['endpoint' => $endpoint])
                ->assertStatus(422)
                ->assertJson([
                    'ok' => false,
                    'status_code' => 410,
                    'expired' => true,
                    'message' => 'Device connection expired. Tap Reconnect and try again.',
                ]);
            $this->assertSame(0, PushSubscription::query()->where('user_id', $user->id)->count());
        } finally {
            $push->setHttpClient(null);
        }
    }
}
