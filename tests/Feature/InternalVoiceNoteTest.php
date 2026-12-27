<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\BackupService;
use App\Services\OrderWorkflowService;
use App\Services\WhatsappMessageService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class InternalVoiceNoteTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('VoicePass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    private function createOrderWithVoiceNote(User $owner, string $voicePath, string $internalNote = 'Secret staff delivery instruction'): Order
    {
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-V001',
            'full_name' => 'Voice Test Customer',
            'primary_phone' => '01755001122',
            'street_address' => 'Mirpur, Dhaka',
            'created_by_id' => $owner->id,
        ]);

        $product = ProductCatalog::query()->create([
            'model_code' => 'V-101',
            'model_name' => 'Test Bed',
            'category' => 'Bed',
            'standard_price' => 20000,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'invoice_no' => 'INV-V001',
            'tracking_token' => bin2hex(random_bytes(24)),
            'customer_id' => $customer->id,
            'sales_manager_id' => $owner->id,
            'fulfillment_source' => FulfillmentSource::Factory,
            'internal_status' => OrderStatus::OrderApproved,
            'approved_at' => now(),
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Mirpur, Dhaka',
            'internal_note' => $internalNote,
            'internal_voice_note_path' => $voicePath,
            'internal_voice_note_mime' => 'audio/webm',
            'internal_voice_note_duration_seconds' => 18,
            'sub_total' => 20000,
            'discount' => 0,
            'delivery_charge' => 500,
            'grand_total' => 20500,
            'advance_paid' => 5000,
            'total_paid' => 5000,
            'due_amount' => 15500,
            'payment_status' => PaymentStatus::PartialPaid,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'model_code_snapshot' => 'V-101',
            'model_name_snapshot' => 'Test Bed',
            'quantity' => 1,
            'unit_price' => 20000,
            'line_total' => 20000,
        ]);

        return $order;
    }

    public function test_voice_note_upload_validation_storage_and_deletion(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'sales.voice@rahima.test', '01755000001', 'Sales Voice');
        $this->actingAs($sales);

        // 1. Rejects non-audio file (e.g. PNG image)
        $badImage = UploadedFile::fake()->create('hack.png', 20, 'image/png');
        $c1 = Livewire::test(CreateOrder::class)
            ->set('voiceNoteUpload', $badImage)
            ->assertSet('data.internal_voice_note_path', null);
        $this->assertStringContainsString('Only audio files', (string) $c1->get('voiceNoteError'));

        // 2. Rejects oversized audio (> 2 MB)
        $tooBig = UploadedFile::fake()->create('long.webm', 2500, 'audio/webm');
        $c2 = Livewire::test(CreateOrder::class)
            ->set('voiceNoteUpload', $tooBig)
            ->assertSet('data.internal_voice_note_path', null);
        $this->assertStringContainsString('2 MB', (string) $c2->get('voiceNoteError'));

        // 3. Accepts valid audio file, stores on private local disk (not public), and deletes on remove
        $validAudio = UploadedFile::fake()->createWithContent('note.webm', "\x1A\x45\xDF\xA3".str_repeat('0', 256));

        $component = Livewire::test(CreateOrder::class)
            ->set('voiceNotePendingDuration', 24)
            ->set('voiceNoteUpload', $validAudio)
            ->assertSet('voiceNoteError', null);

        $storedPath = $component->get('data.internal_voice_note_path');
        $this->assertIsString($storedPath);
        $this->assertStringStartsWith('voice-notes/', $storedPath);
        $this->assertTrue(Storage::disk('local')->exists($storedPath));
        $this->assertFalse(Storage::disk('public')->exists($storedPath));
        $this->assertSame(24, $component->get('data.internal_voice_note_duration_seconds'));

        // Removing voice note deletes the unsaved file from private disk
        $component->call('removeInternalVoiceNote')
            ->assertSet('data.internal_voice_note_path', null);
        $this->assertFalse(Storage::disk('local')->exists($storedPath));
    }

    public function test_voice_note_route_enforces_auth_and_order_permissions_and_handles_missing_file(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $ownerSales = $this->createUser(UserRole::SalesManager, 'owner.voice@rahima.test', '01755000002', 'Owner Sales');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.voice@rahima.test', '01755000004', 'Showroom Staff');
        $factory = $this->createUser(UserRole::FactoryManager, 'fact.voice@rahima.test', '01755000005', 'Factory Staff');

        $voicePath = 'voice-notes/test-perm-check.webm';
        Storage::disk('local')->put($voicePath, "\x1A\x45\xDF\xA3".str_repeat('A', 64));

        try {
            $order = $this->createOrderWithVoiceNote($ownerSales, $voicePath);
            $url = route('erp.orders.voice-note', $order);

            // Guest is redirected to login (never served)
            $this->get($url)->assertRedirect();

            // Factory Manager gets 403 when order is NOT an approved factory order (e.g. Showroom Stock)
            $order->update(['fulfillment_source' => FulfillmentSource::ShowroomStock]);
            $this->actingAs($factory)->get($url)->assertForbidden();

            // Restore to approved Factory order -> Owner Sales, Showroom, and Factory can stream with private headers
            $order->update(['fulfillment_source' => FulfillmentSource::Factory]);
            foreach ([$ownerSales, $showroom, $factory] as $allowed) {
                $this->flushSession();
                $resp = $this->actingAs($allowed)->get($url);
                $resp->assertOk();
                $this->assertStringContainsString('private', (string) $resp->headers->get('Cache-Control'));
                $this->assertSame('nosniff', (string) $resp->headers->get('X-Content-Type-Options'));
            }

            // Order View displays audio player for staff
            $this->flushSession();
            $this->actingAs($showroom);
            Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
                ->assertSuccessful()
                ->assertSee('Internal Note')
                ->assertSee('Secret staff delivery instruction')
                ->assertSee($url, false);

            // Missing file on disk -> 404 on stream route & graceful message on Order View
            Storage::disk('local')->delete($voicePath);
            $this->actingAs($showroom)->get($url)->assertNotFound();

            Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
                ->assertSuccessful()
                ->assertSee('Voice note file is no longer available.');
        } finally {
            Storage::disk('local')->delete($voicePath);
        }
    }

    public function test_updating_order_to_remove_voice_note_deletes_old_file_from_private_disk(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'edit.voice@rahima.test', '01755000006', 'Edit Sales');

        $voicePath = 'voice-notes/test-edit-remove.webm';
        Storage::disk('local')->put($voicePath, "\x1A\x45\xDF\xA3".str_repeat('B', 64));

        try {
            $order = $this->createOrderWithVoiceNote($sales, $voicePath);
            $order->update([
                'internal_status' => OrderStatus::PendingApproval,
                'approved_at' => null,
            ]);

            $item = $order->items()->firstOrFail();

            app(OrderWorkflowService::class)->updateOrderBeforeApproval($sales, $order, [
                'customer_id' => $order->customer_id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => $order->expected_delivery_date->toDateString(),
                'delivery_location' => $order->delivery_location,
                'discount' => '0',
                'delivery_charge' => '500',
                'advance_paid' => '0',
                'internal_note' => 'Updated text note only',
                'internal_voice_note_path' => null,
                'internal_voice_note_mime' => null,
                'internal_voice_note_duration_seconds' => null,
                'items' => [[
                    'product_id' => $item->product_id,
                    'quantity' => 1,
                    'unit_price' => 20000,
                ]],
            ]);

            $order->refresh();
            $this->assertNull($order->internal_voice_note_path);
            $this->assertSame('Updated text note only', $order->internal_note);
            $this->assertFalse(Storage::disk('local')->exists($voicePath));
        } finally {
            Storage::disk('local')->delete($voicePath);
        }
    }

    public function test_voice_note_and_internal_note_are_absent_from_all_customer_facing_outputs(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'cust.voice@rahima.test', '01755000007', 'Cust Sales');

        $secretNote = 'CONFIDENTIAL_STAFF_ONLY_NOTE_991';
        $voicePath = 'voice-notes/test-secret-audio.webm';
        Storage::disk('local')->put($voicePath, "\x1A\x45\xDF\xA3".str_repeat('C', 64));

        try {
            $order = $this->createOrderWithVoiceNote($sales, $voicePath, $secretNote);
            $order->load(['customer', 'items', 'salesManager']);

            // 1. Public tracking page (/track-order?t=...) and short link (/t/{code})
            $trackHtml = $this->get('/track-order?t='.$order->tracking_token)->assertOk()->getContent();
            $this->assertStringNotContainsString($secretNote, $trackHtml);
            $this->assertStringNotContainsString('voice-note', $trackHtml);
            $this->assertStringNotContainsString('test-secret-audio', $trackHtml);

            $shortTrackHtml = $this->get('/t/'.$order->short_code)->assertOk()->getContent();
            $this->assertStringNotContainsString($secretNote, $shortTrackHtml);
            $this->assertStringNotContainsString('voice-note', $shortTrackHtml);

            // 2. WhatsApp messages
            $wa = app(WhatsappMessageService::class);
            foreach (['order_confirmed', 'ready_for_delivery', 'payment_reminder', 'delivered'] as $tpl) {
                $msg = $wa->buildMessageForOrder($order, $tpl);
                $this->assertStringNotContainsString($secretNote, $msg);
                $this->assertStringNotContainsString('voice-note', $msg);
                $this->assertStringNotContainsString('test-secret-audio', $msg);
            }

            // 3. Invoice PDF view
            $invoiceHtml = view('pdf.invoice', [
                'order' => $order,
                'isDraft' => false,
                'forPrint' => false,
                'company' => config('company'),
                'terms' => config('company.terms', []),
                'documentTitle' => 'INVOICE',
                'displayInvoiceNo' => $order->invoice_no,
                'attachmentType' => AttachmentType::InvoicePdf,
                'trackingUrl' => url('/t/'.$order->short_code),
                'qrDataUri' => null,
                'logoDataUri' => null,
                'logoSource' => 'none',
                'advanceMethodLabel' => 'Cash',
                'dueCollected' => 0.0,
                'invoiceDateDhaka' => now()->format('d M Y'),
                'approvedAtDhaka' => now()->format('d M Y, h:i A'),
                'generatedAtDhaka' => now()->format('d M Y, h:i A'),
            ])->render();
            $this->assertStringNotContainsString($secretNote, $invoiceHtml);
            $this->assertStringNotContainsString('voice-note', $invoiceHtml);
            $this->assertStringNotContainsString('test-secret-audio', $invoiceHtml);
        } finally {
            Storage::disk('local')->delete($voicePath);
        }
    }

    public function test_permissions_policy_header_allows_microphone_self_and_create_order_has_cleanup_controls(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $sales = $this->createUser(UserRole::SalesManager, 'sales.mic@rahima.test', '01755000019', 'Sales Mic');

        $resp = $this->actingAs($sales)->get('/erp/orders/create');
        $resp->assertOk();
        $resp->assertHeader('Permissions-Policy', 'camera=(), microphone=(self), geolocation=()');
        $resp->assertSee('Select date');
        $resp->assertSee('Record voice note');
    }

    public function test_full_backup_zip_includes_private_voice_note_files(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $voicePath = 'voice-notes/backup-check-voice.webm';
        Storage::disk('local')->put($voicePath, "\x1A\x45\xDF\xA3".str_repeat('Z', 128));

        $zipPath = null;
        try {
            $relativeZipPath = app(BackupService::class)->createFullBackup();
            $zipPath = Storage::disk('local')->path($relativeZipPath);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath) === true);
            $this->assertNotFalse($zip->locateName('private/'.$voicePath));
            $zip->close();
        } finally {
            Storage::disk('local')->delete($voicePath);
            if ($zipPath && is_file($zipPath)) {
                @unlink($zipPath);
            }
        }
    }
}
