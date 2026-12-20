<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource;
use App\Http\Middleware\EnforceRoleIdleTimeout;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Step53MobileResponsiveTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label(),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_mobile_css_and_role_bottom_navigation_render_correctly(): void
    {
        $this->assertFileExists(resource_path('css/erp-mobile.css'));

        // Guest login page loads minified hashed mobile CSS & app meta tags, without authenticated bottom navigation
        $this->get('/erp/login')
            ->assertOk()
            ->assertSee('erp-mobile-', false)
            ->assertDontSee('fonts.bunny.net', false)
            ->assertDontSee('echo.js', false)
            ->assertSee('apple-mobile-web-app-capable', false)
            ->assertDontSee('erp-mobile-bottom-nav', false);

        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);
        $managerAdmin = $this->createStaff(UserRole::Admin);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        // Sales & Showroom get concise English bottom nav labels (Home, Orders, New, Customers, More)
        foreach ([$sales, $showroom] as $user) {
            $this->actingAs($user)
                ->get('/erp')
                ->assertOk()
                ->assertSee('erp-mobile-bottom-nav', false)
                ->assertSee('>Home<', false)
                ->assertSee('>Orders<', false)
                ->assertSee('>New<', false)
                ->assertSee('>Customers<', false)
                ->assertSee('>More<', false);

            // Hidden on Create Order (has its own sticky action bar)
            $this->actingAs($user)
                ->get('/erp/orders/create')
                ->assertOk()
                ->assertDontSee('erp-mobile-bottom-nav', false);
            $this->flushSession();
        }

        // Factory gets Home, Jobs, Stock, Alerts, More (no + New button)
        $this->actingAs($factory)
            ->get('/erp')
            ->assertOk()
            ->assertSee('erp-mobile-bottom-nav', false)
            ->assertSee('>Home<', false)
            ->assertSee('>Jobs<', false)
            ->assertSee('>Stock<', false)
            ->assertSee('>Alerts<', false)
            ->assertSee('>More<', false)
            ->assertDontSee('>New<', false);
        $this->flushSession();

        // Admin gets Home, Orders, Query, Reports, More
        $this->actingAs($managerAdmin)
            ->get('/erp')
            ->assertOk()
            ->assertSee('erp-mobile-bottom-nav', false)
            ->assertSee('>Home<', false)
            ->assertSee('>Orders<', false)
            ->assertSee('>Query<', false)
            ->assertSee('>Reports<', false)
            ->assertSee('>More<', false);
        $this->flushSession();

        // Super Admin gets Home, Orders, Users, Reports, More + modern welcome hero + PNG PWA icons
        $this->actingAs($admin)
            ->get('/erp')
            ->assertOk()
            ->assertSee('erp-mobile-bottom-nav', false)
            ->assertSee('erp-welcome-hero', false)
            ->assertSee('erp-live-alert-root', false)
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('>Home<', false)
            ->assertSee('>Orders<', false)
            ->assertSee('>Users<', false)
            ->assertSee('>Reports<', false)
            ->assertSee('>More<', false);

        // Verify unread badge caps at "9+" above 9 on the mobile bottom nav
        for ($i = 1; $i <= 11; $i++) {
            \App\Models\ErpNotification::query()->create([
                'recipient_user_id' => $admin->id,
                'title' => "Unread #{$i}",
                'message' => 'Test unread notification',
                'entity_type' => 'system',
                'is_read' => false,
            ]);
        }
        $this->actingAs($admin)
            ->get('/erp')
            ->assertOk()
            ->assertSee('id="erp-mobile-menu-badge"', false)
            ->assertSee('>9+<', false);

        $this->assertFileExists(public_path('images/icon-192.png'));
        $this->assertFileExists(public_path('images/icon-512.png'));
        $this->assertFileExists(public_path('images/icon-512-maskable.png'));
    }

    public function test_live_notification_endpoint_returns_new_order_alerts_and_respects_idle_timeout(): void
    {
        $this->assertFileExists(public_path('manifest.webmanifest'));
        $this->assertFileExists(public_path('sw.js'));
        $this->assertFileExists(public_path('js/erp-notifications.js'));

        // Unauthenticated requests are blocked
        $this->get('/erp/notifications/live')->assertRedirect('/erp/login');

        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'ALERT-101',
            'model_name' => 'Alert Test Sofa',
            'category' => 'Sofa',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0077',
            'full_name' => 'Alert Customer',
            'primary_phone' => '01788776655',
            'created_by_id' => $sales->id,
        ]);

        // Initial sync by Showroom catches latest baseline ID without returning old history items
        $initial = $this->actingAs($showroom)
            ->getJson('/erp/notifications/live?init=1')
            ->assertOk();

        $baselineId = (int) $initial->json('latest_id');

        // Sales submits a new order -> creates unread notification for Showroom
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => 'Mirpur 10, Dhaka',
            'discount' => '0',
            'delivery_charge' => '500.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => 'cash',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000.00'],
            ],
        ]);

        $live = $this->actingAs($showroom)
            ->getJson('/erp/notifications/live?since_id='.$baselineId)
            ->assertOk();

        $live->assertJsonPath('unread_count', 1);
        $items = $live->json('items');
        $this->assertCount(1, $items);
        $this->assertSame('New Order', $items[0]['title']);
        $this->assertSame("ALERT-101 - Submitted by {$sales->name}", $items[0]['message']);
        $this->assertStringNotContainsString($order->invoice_no, $items[0]['message']);
        $this->assertStringNotContainsString('BDT', $items[0]['message']);
        $this->assertSame(OrderResource::getUrl('view', ['record' => $order]), $items[0]['url']);

        // Authenticated dashboard includes live mobile menu badge & latest live alert script
        $this->actingAs($showroom)
            ->get('/erp')
            ->assertOk()
            ->assertSee('erp-mobile-menu-badge', false)
            ->assertSee('erp-notifications.js?v=20261213a', false)
            ->assertSee('erp-mobile-', false);

        // Background polling must NOT refresh idle timeout; expired session gets 401
        $this->withSession([
            EnforceRoleIdleTimeout::SESSION_KEY => now()->subMinutes(120)->timestamp,
        ])->actingAs($showroom)
            ->getJson('/erp/notifications/live?since_id='.$baselineId)
            ->assertStatus(401);
    }
}
