<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Models\VisitorLead;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Phase3SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label().' '.uniqid(),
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

    public function test_url_id_enumeration_cannot_expose_cross_role_records(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('order-attachments/design.jpg', 'img-bytes');
        Storage::disk('local')->put('khata-photos/page.jpg', 'khata-bytes');

        $superAdmin = $this->createStaff(UserRole::SuperAdmin);
        $admin = $this->createStaff(UserRole::Admin);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $sales = $this->createStaff(UserRole::SalesManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'SEC-201',
            'model_name' => 'Security Bed',
            'category' => 'Bed',
            'standard_price' => '40000.00',
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 4,
            'display_qty' => 1,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-8801',
            'full_name' => 'IDOR Test Client',
            'primary_phone' => '01799887766',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        // 1. Unapproved Factory order
        $unapprovedFactory = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'advance_paid' => '0.00',
            'reference_files' => ['order-attachments/design.jpg'],
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '40000.00']],
        ]);
        $unapprovedAttachment = $unapprovedFactory->attachments()->firstOrFail();

        // 2. Approved ShowroomStock order
        $approvedShowroom = $workflow->createOrder($showroom, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'reference_files' => ['order-attachments/design.jpg'],
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '40000.00']],
        ]);
        $showroomDesignAtt = $approvedShowroom->attachments()
            ->where('attachment_type', AttachmentType::ReferenceDesign->value)
            ->firstOrFail();
        $showroomInvoiceAtt = $approvedShowroom->latestInvoiceAttachment();

        // FactoryManager changing ID in URL cannot view unapproved Factory order, ShowroomStock order, or their attachments/invoices
        $this->actingAs($factory);
        $this->assertTrue(in_array($this->get("/erp/orders/{$unapprovedFactory->id}")->getStatusCode(), [403, 404], true));
        $this->assertTrue(in_array($this->get("/erp/orders/{$approvedShowroom->id}")->getStatusCode(), [403, 404], true));
        $this->get(route('erp.attachments.show', $unapprovedAttachment))->assertForbidden();
        $this->get(route('erp.attachments.show', $showroomDesignAtt))->assertForbidden();
        $this->get(route('erp.attachments.show', $showroomInvoiceAtt))->assertForbidden();
        $this->get(route('erp.orders.invoice', $approvedShowroom))->assertForbidden();
        $this->get(route('erp.orders.draft-slip', $unapprovedFactory))->assertForbidden();
        $this->flushSession();

        // SalesManager changing ID in URL to another user's approved order cannot open edit page
        $this->actingAs($sales);
        $this->assertTrue(in_array($this->get("/erp/orders/{$approvedShowroom->id}/edit")->getStatusCode(), [403, 404], true));
        $this->get('/erp/reports/export?type=financial_summary&format=csv')->assertForbidden();
        $this->flushSession();

        // Khata verified edit block & cross-role URL blocks
        $khata = KhataLog::query()->create([
            'factory_manager_id' => $factory->id,
            'entry_date' => now()->toDateString(),
            'category' => 'Mistri Hajira / Labor',
            'photo_urls' => ['khata-photos/page.jpg'],
            'is_verified_by_admin' => true,
            'verified_by_id' => $admin->id,
            'verified_at' => now(),
        ]);

        $this->actingAs($factory)->get("/erp/khata-logs/{$khata->id}/edit")->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get(route('erp.khata.photo', ['khataLog' => $khata->id, 'index' => 0]))->assertForbidden();
        $this->flushSession();

        // Admin blocked from User edit URL & VisitorLead edit URL
        $lead = VisitorLead::query()->create([
            'showroom_manager_id' => $showroom->id,
            'visitor_name' => 'Lead Guest',
            'phone' => '01812345678',
        ]);
        $this->actingAs($admin);
        $this->get("/erp/users/{$sales->id}/edit")->assertForbidden();
        $this->get("/erp/visitor-leads/{$lead->id}/edit")->assertForbidden();
        $this->flushSession();

        // Cross-user private notification isolation
        $adminPrivateNotif = ErpNotification::query()->create([
            'recipient_user_id' => $superAdmin->id,
            'recipient_role' => UserRole::SuperAdmin->value,
            'title' => 'Private Admin Alert',
            'message' => 'Sensitive alert',
            'entity_type' => 'security',
            'entity_id' => $sales->id,
            'is_read' => false,
        ]);
        $this->assertFalse(Gate::forUser($showroom)->allows('view', $adminPrivateNotif));
        $this->assertFalse(Gate::forUser($admin)->allows('view', $adminPrivateNotif));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $adminPrivateNotif));
    }

    public function test_attachment_path_injection_and_svg_xss_vectors_are_blocked(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('khata-photos/secret.jpg', 'secret');
        Storage::disk('local')->put('order-attachments/script.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'SVG-101',
            'model_name' => 'Upload Safety Bed',
            'category' => 'Bed',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-8802',
            'full_name' => 'Upload Safety Client',
            'primary_phone' => '01755443322',
            'created_by_id' => $sales->id,
        ]);

        // Traversal or cross-directory attachment paths must be rejected at creation
        try {
            app(OrderWorkflowService::class)->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'reference_files' => ['khata-photos/secret.jpg'],
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000.00']],
            ]);
            $this->fail('Expected cross-directory path injection to fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid attachment', $e->getMessage());
        }

        // Even if a non-raster file (like SVG) existed on disk, PrivateAttachmentController forces sandbox + attachment download + nosniff
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'reference_files' => ['order-attachments/script.svg'],
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000.00']],
        ]);
        $att = $order->attachments()->firstOrFail();

        $res = $this->actingAs($showroom)->get(route('erp.attachments.show', $att));
        $res->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', 'sandbox');
        $this->assertStringContainsString('attachment;', (string) $res->headers->get('Content-Disposition'));

        // FileUpload form rules reject SVG MIME types on EditProfile (verified even with ->avatar())
        Storage::fake('public');
        $svgUpload = UploadedFile::fake()->createWithContent(
            'evil.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->fillForm([
                'name' => $sales->name,
                'email' => $sales->email,
                'avatar_url' => $svgUpload,
            ])
            ->call('save')
            ->assertHasFormErrors(['avatar_url']);
    }

    public function test_mass_assignment_server_recalculation_and_security_headers(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $product = ProductCatalog::query()->create([
            'model_code' => 'MASS-101',
            'model_name' => 'Recalc Sofa',
            'category' => 'Sofa',
            'standard_price' => '50000.00',
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-8803',
            'full_name' => 'Recalc Client',
            'primary_phone' => '01744332211',
            'created_by_id' => $sales->id,
        ]);

        // Even if attacker tries passing tampered pre-computed totals, server recalculates strictly from items
        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'sub_total' => '1.00',
            'grand_total' => '1.00',
            'due_amount' => '0.00',
            'discount' => '5000.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '10000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '50000.00']],
        ]);

        $this->assertSame('50000.00', $order->sub_total);
        $this->assertSame('46000.00', $order->grand_total);
        $this->assertSame('36000.00', $order->due_amount);

        // EditProfile mass-assignment guard prevents self-promotion to super_admin
        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->set('data.name', 'Updated Sales Name')
            ->set('data.role', UserRole::SuperAdmin->value)
            ->set('data.status', UserStatus::Inactive->value)
            ->call('save')
            ->assertHasNoFormErrors();

        $freshSales = $sales->fresh();
        $this->assertSame('Updated Sales Name', $freshSales->name);
        $this->assertSame(UserRole::SalesManager, $freshSales->role);
        $this->assertSame(UserStatus::Active, $freshSales->status);

        // Security headers verified on public & authenticated routes
        $this->get('/track-order?q='.$order->invoice_no)
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertDontSee('Recalc Client')
            ->assertDontSee('01744332211')
            ->assertDontSee('46,000.00');
    }
}
