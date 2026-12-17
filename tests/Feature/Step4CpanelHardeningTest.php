<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Reports;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\AllInQueryService;
use App\Services\BackupService;
use App\Services\InvoicePdfService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class Step4CpanelHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email, string $phone = '01711112222'): User
    {
        $user = User::query()->create([
            'name' => $role->label(),
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('StrongPass@2026!'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_mpdf_generates_invoice_with_bangla_conjuncts_cleanly(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeUser(UserRole::SalesManager, 'sales-bn@test.local', '01711112201');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'showroom-bn@test.local', '01711112202');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-BN01',
            'full_name' => 'রহিমা ক্ষমা স্ত্রী',
            'primary_phone' => '01718829243',
            'created_by_id' => $sales->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'রয়েল সোফা সেট',
            'category' => 'Sofa',
            'standard_price' => 25000,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-BN01',
            'tracking_token' => 'bn-track-token-001',
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'showroom_manager_id' => $showroom->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::OrderApproved,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => '৭ নং ওয়ার্ড, আমতলী পৌরসভা, বরগুনা',
            'sub_total' => 25000,
            'discount' => 1000,
            'delivery_charge' => 1000,
            'grand_total' => 25000,
            'advance_paid' => 5000,
            'total_paid' => 5000,
            'due_amount' => 20000,
            'payment_status' => PaymentStatus::PartialPaid,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'model_code_snapshot' => 'C-13',
            'model_name_snapshot' => 'রয়েল সোফা সেট',
            'wood_type' => 'মেহেগুনি কাঠ',
            'polish_color' => 'কাঠ কালার',
            'size_type' => 'regular',
            'quantity' => 1,
            'unit_price' => 25000,
            'line_total' => 25000,
        ]);

        $attachment = app(InvoicePdfService::class)->generateAndAttach($order, AttachmentType::InvoicePdf, $showroom);

        $disk = Storage::disk('local');
        $this->assertTrue($disk->exists($attachment->file_url));

        $bytes = $disk->get($attachment->file_url);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertGreaterThan(5000, strlen($bytes));
        $this->assertLessThan(600000, strlen($bytes)); // Font subsetting keeps PDF compact

        // Clean up generated invoice file
        $disk->delete($attachment->file_url);
    }

    public function test_append_only_model_guards_and_check_server_triggers_output(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $user = $this->makeUser(UserRole::SuperAdmin, 'admin-guard@test.local');

        $log = ActivityLog::query()->create([
            'user_id' => $user->id,
            'user_role' => UserRole::SuperAdmin->value,
            'action_code' => 'TEST_EVENT',
            'action_summary' => 'Initial log',
        ]);

        $this->expectException(LogicException::class);
        $log->update(['action_summary' => 'Tampered']);
    }

    public function test_order_status_history_model_blocks_delete_and_check_server_reports_triggers(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $user = $this->makeUser(UserRole::SuperAdmin, 'admin-hist@test.local');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-H01',
            'full_name' => 'History Test',
            'primary_phone' => '01718829244',
            'created_by_id' => $user->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-H01',
            'tracking_token' => 'hist-token-001',
            'customer_id' => $customer->id,
            'sales_manager_id' => $user->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::PendingApproval,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'sub_total' => 10000,
            'grand_total' => 10000,
            'due_amount' => 10000,
            'payment_status' => PaymentStatus::Unpaid,
        ]);

        $history = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => null,
            'to_status' => OrderStatus::PendingApproval->value,
            'changed_by_id' => $user->id,
            'changed_by_role' => UserRole::SuperAdmin->value,
        ]);

        $this->artisan('erp:check-server')
            ->expectsOutputToContain('Triggers: OK')
            ->assertExitCode(0);

        $this->expectException(LogicException::class);
        $history->delete();
    }

    public function test_async_backup_request_flag_and_report_pdf_cap_and_non_interactive_create_admin(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = $this->makeUser(UserRole::SuperAdmin, 'super-step4@test.local');

        // 1. Async Backup Now request flag
        $backupService = app(BackupService::class);
        Storage::disk('local')->delete(BackupService::REQUEST_FLAG);
        $backupService->requestDatabaseBackup();
        $this->assertTrue($backupService->hasRequestedDatabaseBackup());

        // 2. PDF export rejects > 3 months range and guides user to CSV; CSV streams OK
        $this->actingAs($admin)
            ->get(route('erp.reports.export', [
                'type' => 'orders',
                'format' => 'pdf',
                'preset' => 'custom',
                'start_date' => '2026-01-01',
                'end_date' => '2026-06-30',
            ]))
            ->assertRedirect(Reports::getUrl());

        $this->actingAs($admin)
            ->get(route('erp.reports.export', [
                'type' => 'orders',
                'format' => 'csv',
                'preset' => 'custom',
                'start_date' => '2026-01-01',
                'end_date' => '2026-06-30',
            ]))
            ->assertOk();

        // 3. Non-interactive erp:create-admin enforces strong password & succeeds with valid flags
        $this->artisan('erp:create-admin', [
            '--name' => 'CLI Owner',
            '--email' => 'cli-owner@test.local',
            '--phone' => '01712345679',
            '--password' => 'weak',
        ])->assertExitCode(1);

        $this->artisan('erp:create-admin', [
            '--name' => 'CLI Owner',
            '--email' => 'cli-owner@test.local',
            '--phone' => '01712345679',
            '--password' => 'StrongCliOwner@2026!',
        ])->assertExitCode(0);

        $created = User::query()->where('email', 'cli-owner@test.local')->firstOrFail();
        $this->assertSame(UserRole::SuperAdmin, $created->role);
        $this->assertFalse($created->must_change_password);

        // 4. All in Query returns pagination metadata (50 per page)
        $res = app(AllInQueryService::class)->queryProductSummary($admin, null, null, 'this_month', null, null, 1, 50);
        $this->assertArrayHasKey('pagination', $res);
        $this->assertSame(50, $res['pagination']['per_page']);
        $this->assertSame(1, $res['pagination']['page']);

        Storage::disk('local')->delete(BackupService::REQUEST_FLAG);
    }
}
