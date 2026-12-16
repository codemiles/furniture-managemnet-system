<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\Auth\MathChallengeService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class Step52SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role, array $overrides = []): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create(array_merge([
            'name' => $role->label(),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ], $overrides));

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_unauthenticated_erp_subroutes_redirect_cleanly_to_erp_login_and_include_security_headers(): void
    {
        $this->get('/erp/reports/export')
            ->assertRedirect('/erp/login')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('/track-order')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_must_change_password_blocks_custom_erp_export_routes_until_changed(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = $this->createStaff(UserRole::SuperAdmin, ['must_change_password' => true]);

        $this->actingAs($admin)
            ->get('/erp/reports/export?type=financial_summary&format=csv')
            ->assertRedirect(route('filament.admin.pages.force-password-change'));
    }

    public function test_factory_manager_cannot_download_invoice_attachment_directly(): void
    {
        Storage::fake('local');
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'SEC-101',
            'model_name' => 'Security Sofa',
            'category' => 'Sofa',
            'standard_price' => '30000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-7001',
            'full_name' => 'Test Buyer',
            'primary_phone' => '01788990011',
            'street_address' => 'Road 1',
            'area_thana' => 'Banani',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '30000.00']],
        ]);
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);

        $invoiceAttachment = OrderAttachment::query()
            ->where('order_id', $order->id)
            ->where('attachment_type', AttachmentType::InvoicePdf->value)
            ->firstOrFail();

        $this->actingAs($factory)
            ->get(route('erp.attachments.show', $invoiceAttachment))
            ->assertForbidden();
    }

    public function test_math_challenge_is_ip_bound_and_archived_products_cannot_be_ordered(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $math = app(MathChallengeService::class);

        $challenge = $math->issue(null, '10.0.0.1');
        if (preg_match('/(\d+)\s*([+\-×])\s*(\d+)/u', $challenge->question, $m)) {
            $ans = (string) match ($m[2]) {
                '+' => (int) $m[1] + (int) $m[3],
                '-' => (int) $m[1] - (int) $m[3],
                '×' => (int) $m[1] * (int) $m[3],
            };
        } else {
            $this->fail('Could not parse challenge.');
        }

        // Different IP is rejected
        $this->assertFalse($math->verify($challenge->id, null, $ans, '10.0.0.2'));

        // Archived product blocked in createOrder
        $archived = ProductCatalog::query()->create([
            'model_code' => 'OLD-999',
            'model_name' => 'Archived Model',
            'category' => 'Sofa',
            'standard_price' => '10000.00',
            'is_active' => false,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-7002',
            'full_name' => 'Test Buyer 2',
            'primary_phone' => '01788990022',
            'street_address' => 'Road 2',
            'area_thana' => 'Banani',
            'district' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        try {
            app(OrderWorkflowService::class)->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(10)->toDateString(),
                'items' => [['product_id' => $archived->id, 'quantity' => 1, 'unit_price' => '10000.00']],
            ]);
            $this->fail('Expected archived product to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('archived', strtolower($e->getMessage()));
        }
    }
}
