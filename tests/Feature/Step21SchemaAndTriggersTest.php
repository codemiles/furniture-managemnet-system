<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\SequenceService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class Step21SchemaAndTriggersTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_twenty_spec_tables_and_supporting_tables_exist(): void
    {
        $expectedTables = [
            'users',
            'customers',
            'products_catalog',
            'showroom_stock',
            'raw_materials',
            'stock_movements',
            'khata_logs',
            'orders',
            'order_items',
            'order_attachments',
            'order_status_history',
            'order_revisions',
            'order_change_requests',
            'payment_transactions',
            'delivery_records',
            'servicing_tickets',
            'showroom_expenses',
            'visitor_leads',
            'notifications',
            'activity_logs',
            'id_sequences',
            'login_challenges',
        ];

        foreach ($expectedTables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected table [{$table}] to exist.");
        }
    }

    public function test_all_money_columns_use_decimal_12_2(): void
    {
        $moneyColumns = [
            'products_catalog' => ['standard_price'],
            'orders' => ['sub_total', 'discount', 'delivery_charge', 'grand_total', 'advance_paid', 'total_paid', 'due_amount'],
            'order_items' => ['unit_price', 'line_total'],
            'order_change_requests' => ['price_delta'],
            'payment_transactions' => ['amount'],
            'delivery_records' => ['due_collected_on_delivery'],
            'servicing_tickets' => ['servicing_cost'],
            'showroom_expenses' => ['amount'],
            'khata_logs' => ['total_amount'],
        ];

        $database = DB::getDatabaseName();

        foreach ($moneyColumns as $table => $columns) {
            foreach ($columns as $column) {
                $col = DB::selectOne(
                    'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [$database, $table, $column]
                );

                $this->assertNotNull($col, "Column {$table}.{$column} missing.");
                $this->assertSame('decimal(12,2)', strtolower($col->COLUMN_TYPE), "Column {$table}.{$column} must be decimal(12,2).");
            }
        }
    }

    public function test_activity_logs_and_order_status_history_are_append_only_via_mysql_triggers(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $log = ActivityLog::query()->create([
            'user_id' => $admin->id,
            'user_role' => UserRole::SuperAdmin->value,
            'action_code' => 'TEST_EVENT',
            'action_summary' => 'Append-only trigger verification',
            'ip_address' => '127.0.0.1',
        ]);

        try {
            DB::table('activity_logs')->where('id', $log->id)->update(['action_summary' => 'Tampered']);
            $this->fail('Expected UPDATE on activity_logs to be blocked by trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            DB::table('activity_logs')->where('id', $log->id)->delete();
            $this->fail('Expected DELETE on activity_logs to be blocked by trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9001',
            'full_name' => 'Test Customer',
            'primary_phone' => '01711111111',
            'street_address' => 'Road 1',
            'area_thana' => 'Dhanmondi',
            'district' => 'Dhaka',
            'created_by_id' => $admin->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-9001',
            'tracking_token' => Str::random(40),
            'customer_id' => $customer->id,
            'sales_manager_id' => $admin->id,
            'fulfillment_source' => 'factory',
            'sub_total' => 10000,
            'discount' => 0,
            'delivery_charge' => 500,
            'grand_total' => 10500,
            'advance_paid' => 0,
            'total_paid' => 0,
            'due_amount' => 10500,
            'payment_status' => 'unpaid',
            'is_payment_verified' => false,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'internal_status' => 'pending_approval',
        ]);

        $history = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => null,
            'to_status' => 'pending_approval',
            'changed_by_id' => $admin->id,
            'changed_by_role' => UserRole::SalesManager->value,
            'remarks' => 'Order created',
        ]);

        try {
            DB::table('order_status_history')->where('id', $history->id)->update(['remarks' => 'Tampered']);
            $this->fail('Expected UPDATE on order_status_history to be blocked by trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            DB::table('order_status_history')->where('id', $history->id)->delete();
            $this->fail('Expected DELETE on order_status_history to be blocked by trigger.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_sequence_service_generates_atomic_customer_and_invoice_codes(): void
    {
        $sequences = app(SequenceService::class);

        $this->assertSame('CUST-0001', $sequences->nextCustomerCode());
        $this->assertSame('CUST-0002', $sequences->nextCustomerCode());
        $this->assertSame('INV-0001', $sequences->nextInvoiceNumber());
        $this->assertSame('INV-0002', $sequences->nextInvoiceNumber());
    }

    public function test_seeder_creates_all_four_roles_and_super_admin(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        foreach (UserRole::cases() as $role) {
            $this->assertDatabaseHas('roles', ['name' => $role->value]);
        }

        $admin = User::query()->where('email', 'admin@rahimaenterprise.local')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->hasRole(UserRole::SuperAdmin->value));
    }
}
