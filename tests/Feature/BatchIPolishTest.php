<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\AllInQueryService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class BatchIPolishTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name, UserStatus $status = UserStatus::Active): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchIPass88'),
            'role' => $role,
            'status' => $status,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_css_only_bottom_spacer_and_service_worker_version_bump(): void
    {
        $css = file_get_contents(resource_path('css/erp-mobile.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('--erp-mobile-bottom-spacer:', $css);
        $this->assertStringNotContainsString('body.erp-has-mobile-nav .fi-main', $css);

        $sw = file_get_contents(public_path('sw.js'));
        $this->assertIsString($sw);
        $this->assertMatchesRegularExpression("/CACHE_VERSION = 'rahima-erp-static-v2026\\d{4}[a-z]'/", $sw);
        $this->assertStringContainsString("request.mode === 'navigate'", $sw);
        $this->assertFileExists(base_path('scripts/mobile-bottom-audit.js'));

        // Guard against the CSS minifier stripping spaces around '+' inside calc()
        $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
        $builtCssPath = public_path('build/'.($manifest['resources/css/erp-mobile.css']['file'] ?? ''));
        $this->assertFileExists($builtCssPath);
        $builtCss = (string) file_get_contents($builtCssPath);
        $this->assertStringContainsString('calc(var(--erp-bottom-nav-h) + var(--erp-bottom-fab-extra)', $builtCss);
    }

    public function test_users_panel_chips_role_sorting_relative_login_and_call_whatsapp_buttons(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $superAdmin->forceFill(['last_login_at' => now()])->save();

        $factory = $this->createUser(UserRole::FactoryManager, 'fact.bi@rahima.test', '01799110001', 'Zed Factory');
        $factory->forceFill(['last_login_at' => now()->subDays(5)])->save();

        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.bi@rahima.test', '01799110002', 'Alpha Showroom');
        $showroom->forceFill(['last_login_at' => now()->subDay()])->save();

        $inactiveAdmin = $this->createUser(UserRole::Admin, 'inact.bi@rahima.test', '01799110003', 'Inactive Admin', UserStatus::Inactive);

        $component = Livewire::actingAs($superAdmin)
            ->test(ListUsers::class)
            ->assertSuccessful()
            ->assertSee('All')
            ->assertSee('Active')
            ->assertSee('Inactive')
            ->assertSee('tel:+8801799110002', false)
            ->assertSee('https://wa.me/8801799110002', false)
            ->assertSee('Yesterday')
            ->assertSee('5 days ago')
            ->assertSee('Never')
            ->assertSee('Reset password');

        // Verify order: Active SuperAdmin -> Active Showroom -> Active Factory -> Inactive Admin
        $orderedIds = $component->instance()->getUsers()->pluck('id')->all();
        $this->assertLessThan(array_search($showroom->id, $orderedIds, true), array_search($superAdmin->id, $orderedIds, true));
        $this->assertLessThan(array_search($factory->id, $orderedIds, true), array_search($showroom->id, $orderedIds, true));
        $this->assertLessThan(array_search($inactiveAdmin->id, $orderedIds, true), array_search($factory->id, $orderedIds, true));
    }

    public function test_all_in_query_product_rows_include_order_grand_total_and_model_price_label(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createUser(UserRole::SalesManager, 'sales.bi@rahima.test', '01799110004', 'Sales BI');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-BI01',
            'full_name' => 'Query Buyer',
            'primary_phone' => '01799112233',
            'street_address' => 'Mirpur',
            'created_by_id' => $sales->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'BI-10',
            'model_name' => 'Test Table',
            'category' => 'Table',
            'standard_price' => '15500.00',
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-9910',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::OrderApproved,
            'approved_at' => now(),
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Mirpur',
            'sub_total' => '15500.00',
            'discount' => '1500.00',
            'delivery_charge' => '0.00',
            'grand_total' => '14000.00',
            'advance_paid' => '3000.00',
            'total_paid' => '3000.00',
            'due_amount' => '11000.00',
            'is_payment_verified' => true,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'model_code_snapshot' => 'BI-10',
            'model_name_snapshot' => 'Test Table',
            'quantity' => 1,
            'unit_price' => '15500.00',
            'line_total' => '15500.00',
        ]);

        $result = app(AllInQueryService::class)->queryProductSummary($superAdmin, $product->id, null, 'this_month');
        $this->assertCount(1, $result['rows']);
        $this->assertSame('15500.00', $result['rows'][0]['model_value']);
        $this->assertSame('14000.00', $result['rows'][0]['grand_total']);

        $viewHtml = file_get_contents(resource_path('views/filament/pages/all-in-query.blade.php'));
        $this->assertIsString($viewHtml);
        $this->assertStringContainsString('Model price:', $viewHtml);
        $this->assertStringContainsString("row['grand_total']", $viewHtml);
    }
}
