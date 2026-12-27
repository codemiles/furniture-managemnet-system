<?php

namespace Tests\Feature;

use App\Console\Commands\DeployNotifyCommand;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\ErpNotificationResource\Pages\ListErpNotifications;
use App\Filament\Resources\ShowroomExpenseResource\Pages\ListShowroomExpenses;
use App\Filament\Resources\ShowroomStockResource\Pages\ListShowroomStocks;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Support\DeployedVersion;
use App\Support\NotificationPresenter;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class BatchDPolishTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name = 'Staff User'): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('CurrentPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_notifications_format_every_order_type_with_invoice_and_customer_name_without_phone_or_address(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.notif@rahima.test', '01711110001', 'Kamal Sales');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'showroom.notif@rahima.test', '01711110002', 'Rahim Showroom');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0901',
            'full_name' => 'Demo Buyer',
            'primary_phone' => '01799001122',
            'street_address' => 'House 44, Secret Road, Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-901',
            'model_name' => 'Royal Sofa',
            'category' => 'Sofa',
            'standard_price' => 25000,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-0901',
            'tracking_token' => 'tok_test_0901',
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::InProduction,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'delivery_location' => 'House 44, Secret Road, Dhaka',
            'sub_total' => 25000,
            'discount' => 0,
            'delivery_charge' => 1000,
            'grand_total' => 26000,
            'advance_paid' => 5000,
            'total_paid' => 5000,
            'due_amount' => 21000,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'model_code_snapshot' => 'C-901',
            'model_name_snapshot' => 'Royal Sofa',
            'quantity' => 2,
            'unit_price' => 12500,
            'line_total' => 25000,
        ]);

        $cases = [
            ['order', 'New Order', 'INV-0901 - submitted by Kamal Sales (01799001122)', 'Order submitted'],
            ['order', 'Order Approved', 'INV-0901 - Approved by Rahim Showroom', 'Order approved'],
            ['order', 'Correction Requested: INV-0901', 'Fix size please by Rahim Showroom', 'Correction needed'],
            ['order', 'New Production Order', 'INV-0901 - Expected 30 Dec 2026', 'New Production Order'],
            ['order', 'Order Understood', 'INV-0901 - Understood by Factory Lead', 'Order understood'],
            ['order', 'Production Started', 'INV-0901 - Production started by Factory Lead', 'Production started'],
            ['order', 'Production Done', 'INV-0901 - Quality Verified by Factory Lead', 'Production done'],
            ['order', 'Showroom Quality Verified', 'INV-0901 - Polish verified by Rahim Showroom', 'Quality verified'],
            ['order', 'Ready to Deliver', 'INV-0901 - Marked Ready to Deliver by Rahim Showroom', 'Ready to deliver'],
            ['order', 'Order Delivered', 'INV-0901 - Delivered by Rahim Showroom', 'Order delivered'],
            ['order', 'Payment Received', 'INV-0901 - Due collected by Rahim Showroom', 'Payment received'],
            ['delivery_reminder', 'Only 1 day left · INV-0901', 'Demo Buyer · 01799001122 · House 44', 'Delivery tomorrow'],
        ];

        $created = collect();
        foreach ($cases as [$entityType, $rawTitle, $rawMsg, $expectedTitle]) {
            $notif = ErpNotification::query()->create([
                'recipient_user_id' => $showroom->id,
                'recipient_role' => UserRole::ShowroomManager->value,
                'title' => $rawTitle,
                'message' => $rawMsg,
                'entity_type' => $entityType,
                'entity_id' => $order->id,
                'is_read' => false,
            ]);
            $created->push([$notif, $expectedTitle]);
        }

        $ordersById = NotificationPresenter::loadOrdersFor($created->pluck(0));

        foreach ($created as [$notif, $expectedTitle]) {
            $presented = NotificationPresenter::present($notif, $ordersById);
            $this->assertSame($expectedTitle, $presented['title']);
            $this->assertSame('INV-0901 · Demo Buyer', $presented['line1']);
            $this->assertStringContainsString('Royal Sofa × 2', (string) $presented['line2']);

            $combined = implode(' ', array_filter([
                $presented['title'],
                $presented['line1'],
                $presented['line2'],
                $presented['line3'],
                $presented['fallback'],
            ]));
            $this->assertStringNotContainsString('01799001122', $combined);
            $this->assertStringNotContainsString('Secret Road', $combined);
        }

        // Stored DB row for legacy notification must remain untouched
        $firstStored = $created->first()[0]->fresh();
        $this->assertSame('New Order', $firstStored->title);

        // Livewire page renders the clean format
        $this->actingAs($showroom);
        Livewire::test(ListErpNotifications::class)
            ->assertSuccessful()
            ->assertSee('Order approved')
            ->assertSee('INV-0901 · Demo Buyer')
            ->assertSee('Royal Sofa × 2')
            ->assertDontSee('01799001122')
            ->assertDontSee('Secret Road');
    }

    public function test_edit_user_clears_password_fields_logs_without_secret_and_shows_toast(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $target = $this->createUser(UserRole::SalesManager, 'target.pwd@rahima.test', '01711110005', 'Target Staff');

        $this->actingAs($superAdmin);

        $newPlain = 'freshpass99';

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->fillForm([
                'password' => $newPlain,
                'password_confirmation' => $newPlain,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.password', null)
            ->assertSet('data.password_confirmation', null)
            ->assertDispatched('erp-reset-password-fields')
            ->assertNotified('Password updated for Target Staff');

        $target->refresh();
        $this->assertTrue(Hash::check($newPlain, $target->password));

        $log = ActivityLog::query()->where('action_code', 'PASSWORD_CHANGED')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Password changed for user Target Staff', $log->action_summary);
        $this->assertStringNotContainsString($newPlain, $log->action_summary);
    }

    public function test_edit_profile_clears_password_fields_collapses_section_and_logs_without_secret(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $staff = $this->createUser(UserRole::SalesManager, 'self.pwd@rahima.test', '01711110006', 'Self Staff');
        $this->actingAs($staff);

        $newPlain = 'mynewpass99';

        Livewire::test(EditProfile::class)
            ->set('editingPassword', true)
            ->set('currentPassword', 'CurrentPass88')
            ->set('newPassword', $newPlain)
            ->set('newPasswordConfirmation', $newPlain)
            ->call('savePassword')
            ->assertHasNoErrors()
            ->assertSet('currentPassword', '')
            ->assertSet('newPassword', '')
            ->assertSet('newPasswordConfirmation', '')
            ->assertSet('editingPassword', false)
            ->assertDispatched('erp-password-saved')
            ->assertNotified('Password changed. Other devices were signed out.');

        $staff->refresh();
        $this->assertTrue(Hash::check($newPlain, $staff->password));

        $log = ActivityLog::query()->where('action_code', 'PASSWORD_CHANGED')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Password changed for user Self Staff', $log->action_summary);
        $this->assertStringNotContainsString($newPlain, $log->action_summary);
    }

    public function test_deploy_notification_sends_to_super_admin_only_and_dedups_same_commit(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $this->createUser(UserRole::Admin, 'admin.dep@rahima.test', '01711110007', 'Admin Staff');
        $this->createUser(UserRole::ShowroomManager, 'show.dep@rahima.test', '01711110008', 'Showroom Staff');

        $versionFile = storage_path(DeployedVersion::FILE_RELATIVE);
        $commitFile = storage_path(DeployNotifyCommand::LAST_NOTIFIED_COMMIT_FILE);
        @unlink($versionFile);
        @unlink($commitFile);

        try {
            $this->artisan('erp:deploy-notify', ['status' => 'success', '--commit' => 'abc1234'])->assertExitCode(0);
            $this->artisan('erp:deploy-notify', ['status' => 'success', '--commit' => 'abc1234'])->assertExitCode(0);

            $deployNotifs = ErpNotification::query()->where('entity_type', 'deploy')->get();
            $this->assertCount(1, $deployNotifs);
            $this->assertSame('super_admin', $deployNotifs->first()->recipient_role);
            $this->assertSame('App updated', $deployNotifs->first()->title);
            $this->assertStringContainsString('Version abc1234 deployed on', $deployNotifs->first()->message);

            // A NEW commit DOES send a new notification
            $this->artisan('erp:deploy-notify', ['status' => 'success', '--commit' => 'def5678'])->assertExitCode(0);
            $this->assertSame(2, ErpNotification::query()->where('entity_type', 'deploy')->count());
        } finally {
            @unlink($versionFile);
            @unlink($commitFile);
        }
    }

    public function test_showroom_pages_render_clean_cards_unified_title_and_role_visibility(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.cards@rahima.test', '01711110009', 'Showroom Lead');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.cards@rahima.test', '01711110010', 'Factory Lead');

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'C-13',
            'category' => 'Sofa',
            'default_wood_type' => 'Meheguni',
            'default_polish_color' => 'Natural',
            'standard_price' => 14500,
            'is_active' => true,
        ]);

        ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 3,
            'display_qty' => 1,
        ]);

        // Showroom Manager sees price & specs on Showroom Stock
        $this->actingAs($showroom);
        Livewire::test(ListShowroomStocks::class)
            ->assertSuccessful()
            ->assertSee('C-13')
            ->assertSee('Meheguni · Natural')
            ->assertSee('14,500');

        // Factory Manager cannot access Showroom Stock (existing policy preserved)
        $this->actingAs($factory);
        Livewire::test(ListShowroomStocks::class)
            ->assertForbidden();

        // Petty Cash / Expenses: empty state + Add expense CTA
        $this->actingAs($showroom);
        Livewire::test(ListShowroomExpenses::class)
            ->assertSuccessful()
            ->assertSee('Petty Cash / Expenses')
            ->assertSee('No petty cash expenses yet')
            ->assertSee('Add expense');

        ShowroomExpense::query()->create([
            'expense_date' => now()->toDateString(),
            'expense_head' => 'Guest Tea & Snacks',
            'amount' => 450,
            'notes' => 'Morning guest tea',
            'showroom_manager_id' => $showroom->id,
        ]);

        Livewire::test(ListShowroomExpenses::class)
            ->assertSuccessful()
            ->assertSee('Petty Cash / Expenses')
            ->assertSee('Guest Tea & Snacks')
            ->assertSee('Morning guest tea')
            ->assertSee('450')
            ->assertSee('by Showroom Lead');
    }
}
