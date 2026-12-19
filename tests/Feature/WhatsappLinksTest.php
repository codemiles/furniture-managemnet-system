<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServicingTicketStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ServicingTicket;
use App\Models\User;
use App\Models\WhatsappLog;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use App\Support\WhatsappLink;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WhatsappLinksTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(UserRole $role, string $email, string $phone): User
    {
        $user = User::query()->create([
            'name' => $role->label(),
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('StrongPass@2026!'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_bangladesh_phone_normalization_handles_all_common_formats(): void
    {
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('01718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('+8801718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('8801718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('008801718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('1718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('88001718829243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('+880 1718-829 243'));
        $this->assertSame('8801718829243', WhatsappLink::normalizeBangladeshPhone('০১৭১৮৮২৯২৪৩'));
        $this->assertNull(WhatsappLink::normalizeBangladeshPhone(''));
        $this->assertNull(WhatsappLink::normalizeBangladeshPhone('123'));
    }

    public function test_all_order_whatsapp_urls_target_the_customers_own_number(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager, 'sales-wa@test.local', '01799000111');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-WA1',
            'full_name' => 'নিখিল চন্দ্র',
            'primary_phone' => '01718-829 243',
            'created_by_id' => $sales->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-WA01',
            'tracking_token' => 'wa-token-001',
            'customer_id' => $customer->id,
            'sales_manager_id' => $sales->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::OrderApproved,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'sub_total' => 10800,
            'delivery_charge' => 1000,
            'grand_total' => 11800,
            'advance_paid' => 2000,
            'total_paid' => 2000,
            'due_amount' => 9800,
            'payment_status' => PaymentStatus::PartialPaid,
            'is_payment_verified' => true,
            'approved_at' => now(),
        ]);

        $service = app(OrderWorkflowService::class);

        $invoiceUrl = $service->buildWhatsappInvoiceUrl($order);
        $confirmUrl = $service->buildWhatsappConfirmationUrl($order, 'Check polish color');
        $readyUrl = $service->buildWhatsappReadyUrl($order);

        $this->assertStringStartsWith('https://wa.me/8801718829243?text=', $invoiceUrl);
        $this->assertStringStartsWith('https://wa.me/8801718829243?text=', $confirmUrl);
        $this->assertStringStartsWith('https://wa.me/8801718829243?text=', $readyUrl);
        $this->assertStringContainsString('INV-WA01', rawurldecode($invoiceUrl));
        $this->assertStringContainsString('polished-photos', rawurldecode($confirmUrl));
        $this->assertStringContainsString('ডেলিভারির জন্য সম্পূর্ণ প্রস্তুত', rawurldecode($readyUrl));
    }

    public function test_new_whatsapp_buttons_visibility_alt_phone_logging_and_factory_block(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $showroom = $this->makeStaff(UserRole::ShowroomManager, 'showroom-wa2@test.local', '01799000201');
        $admin = $this->makeStaff(UserRole::Admin, 'admin-wa2@test.local', '01799000202');
        $superAdmin = $this->makeStaff(UserRole::SuperAdmin, 'super-wa2@test.local', '01799000203');
        $factory = $this->makeStaff(UserRole::FactoryManager, 'factory-wa2@test.local', '01799000204');

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-WA2',
            'full_name' => 'রহিমা বেগম',
            'primary_phone' => '01711223344',
            'alt_phone' => '01855667788',
            'created_by_id' => $showroom->id,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-WA02',
            'tracking_token' => 'wa-token-002-123456789012345678901234',
            'customer_id' => $customer->id,
            'sales_manager_id' => $showroom->id,
            'showroom_manager_id' => $showroom->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::Delivered,
            'expected_delivery_date' => now()->addDays(2)->toDateString(),
            'sub_total' => 20000,
            'delivery_charge' => 1000,
            'grand_total' => 21000,
            'advance_paid' => 5000,
            'total_paid' => 21000,
            'due_amount' => 0,
            'payment_status' => PaymentStatus::AllPaid,
            'is_payment_verified' => true,
            'revision_no' => 1,
            'approved_at' => now()->subDays(2),
            'delivered_at' => now(),
        ]);

        $wa = app(WhatsappMessageService::class);

        // Role visibility: showroom, admin, super_admin can see; factory_manager NEVER sees them
        foreach ([$showroom, $admin, $superAdmin] as $allowedUser) {
            $this->assertTrue($wa->canShowAllPaidButton($allowedUser, $order));
            $this->assertTrue($wa->canShowRevisedButton($allowedUser, $order));
            $this->assertFalse($wa->canShowCancelledButton($allowedUser, $order));
        }

        $this->assertFalse(WhatsappMessageService::canUse($factory));
        $this->assertFalse($wa->canShowAllPaidButton($factory, $order));
        $this->assertFalse($wa->canShowRevisedButton($factory, $order));
        $this->assertFalse($wa->canShowServicingButton($factory, $order));
        $this->assertFalse($wa->canShowCancelledButton($factory, $order));

        // Alternate phone selection
        $this->assertTrue($wa->hasAlternatePhone($order));
        $altResult = $wa->openAndLog($showroom, $order, 'all_paid_invoice', 'alt');
        $this->assertStringStartsWith('https://wa.me/8801855667788?text=', (string) $altResult['url']);
        $this->assertStringContainsString('ALL PAID', rawurldecode((string) $altResult['url']));
        $this->assertInstanceOf(WhatsappLog::class, $altResult['log']);
        $this->assertSame('8801855667788', $altResult['log']->phone);
        $this->assertSame('all_paid_invoice', $altResult['log']->message_type);

        // Last opened label includes user name & Dhaka date
        $label = $wa->lastOpenedLabel($order->fresh('whatsappLogs.user'), 'all_paid_invoice');
        $this->assertStringContainsString('Last opened:', (string) $label);
        $this->assertStringContainsString($showroom->name, (string) $label);

        // Revised invoice message + log
        $revResult = $wa->openAndLog($admin, $order, 'revised_invoice', 'primary');
        $this->assertStringStartsWith('https://wa.me/8801711223344?text=', (string) $revResult['url']);
        $this->assertStringContainsString('আপডেট করা হয়েছে', rawurldecode((string) $revResult['url']));

        // Servicing ticket: opened -> servicing_opened, completed -> servicing_completed
        $ticket = ServicingTicket::query()->create([
            'order_id' => $order->id,
            'created_by_id' => $showroom->id,
            'issue_details' => 'Leg polish scratch',
            'servicing_cost' => 0,
            'status' => ServicingTicketStatus::Required,
        ]);
        $order->unsetRelation('servicingTickets');
        $this->assertSame('servicing_opened', $wa->servicingMessageTypeFor($order));
        $this->assertTrue($wa->canShowServicingButton($showroom, $order));
        $srvOpen = $wa->openAndLog($showroom, $order, 'servicing_opened', 'primary');
        $this->assertStringContainsString('সার্ভিসিং রিকোয়েস্ট', rawurldecode((string) $srvOpen['url']));

        $ticket->update(['status' => ServicingTicketStatus::Done, 'resolved_at' => now()]);
        $order->unsetRelation('servicingTickets');
        $this->assertSame('servicing_completed', $wa->servicingMessageTypeFor($order));
        $srvDone = $wa->openAndLog($showroom, $order, 'servicing_completed', 'primary');
        $this->assertStringContainsString('সফলভাবে সম্পন্ন হয়েছে', rawurldecode((string) $srvDone['url']));

        // Cancelled order button visibility & message
        $order->forceFill(['internal_status' => OrderStatus::Cancelled])->save();
        $this->assertTrue($wa->canShowCancelledButton($superAdmin, $order));
        $cancelResult = $wa->openAndLog($superAdmin, $order, 'order_cancelled', 'primary');
        $this->assertStringContainsString('বাতিল করা হয়েছে', rawurldecode((string) $cancelResult['url']));

        // Invalid phone returns null URL (no broken wa.me link)
        $customer->update(['primary_phone' => 'invalid', 'alt_phone' => null]);
        $order->unsetRelation('customer');
        $noPhoneResult = $wa->openAndLog($showroom, $order, 'order_cancelled', 'primary');
        $this->assertNull($noPhoneResult['url']);
        $this->assertNull($noPhoneResult['log']);

        // Factory manager is forbidden from calling openAndLog
        $this->expectException(AuthorizationException::class);
        $wa->openAndLog($factory, $order, 'invoice', 'primary');
    }
}
