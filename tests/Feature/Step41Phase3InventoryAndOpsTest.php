<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\KhataLogResource\Pages\ViewKhataLog;
use App\Filament\Resources\ShowroomExpenseResource\Pages\CreateShowroomExpense;
use App\Filament\Resources\VisitorLeadResource\Pages\CreateVisitorLead;
use App\Models\KhataLog;
use App\Models\ProductCatalog;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\InventoryService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Step41Phase3InventoryAndOpsTest extends TestCase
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

    public function test_raw_material_stock_in_negative_guard_return_and_role_isolation(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $this->actingAs($sales)->get('/erp/raw-materials')->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/raw-materials')->assertForbidden();
        $this->flushSession();
        $this->actingAs($factory)->get('/erp/raw-materials')->assertOk();

        $material = RawMaterial::query()->create([
            'name' => 'Chittagong Teak Kath',
            'category' => 'Wood / Kath',
            'unit' => 'CFT',
            'current_stock' => '0.00',
            'low_stock_threshold' => '10.00',
        ]);

        $inventory = app(InventoryService::class);

        // Showroom cannot do raw material stock in
        try {
            $inventory->rawMaterialStockIn($showroom, $material, '15');
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Stock in 25 CFT
        $material = $inventory->rawMaterialStockIn($factory, $material, '25.00', 'New timber lot');
        $this->assertSame('25.00', $material->current_stock);

        // Negative stock guard blocks issuing 30 CFT when only 25 available
        try {
            $inventory->rawMaterialProductionOut($factory, $material, '30.00');
            $this->fail('Expected negative stock block.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Insufficient stock', $e->getMessage());
        }

        // Issue 18 CFT -> remaining 7.00 (below threshold 10.00) -> triggers Low Stock Alert notification
        $material = $inventory->rawMaterialProductionOut($factory, $material, '18.00', null, 'Sofa frames');
        $this->assertSame('7.00', $material->current_stock);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::FactoryManager->value,
            'title' => 'Low Stock Alert',
            'entity_type' => 'raw_material',
            'entity_id' => $material->id,
        ]);

        // Return 5 CFT -> remaining 12.00
        $material = $inventory->rawMaterialReturnIn($factory, $material, '5.00', null, 'Unused cut pieces');
        $this->assertSame('12.00', $material->current_stock);

        $this->assertDatabaseHas('stock_movements', [
            'item_type' => 'raw_material',
            'item_id' => $material->id,
            'movement_type' => StockMovementType::ReturnIn->value,
            'quantity' => '5.00',
        ]);
    }

    public function test_showroom_stock_replenishment_and_role_access(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $product = ProductCatalog::query()->create([
            'model_code' => 'BED-900',
            'model_name' => 'Showroom Bed',
            'category' => 'Bed',
            'standard_price' => '48000.00',
            'is_active' => true,
        ]);

        $this->actingAs($factory)->get('/erp/showroom-stocks')->assertForbidden();
        $this->flushSession();
        $this->actingAs($sales)->get('/erp/showroom-stocks')->assertOk();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/showroom-stocks')->assertOk();

        $stock = app(InventoryService::class)->addShowroomStock($showroom, $product, 3, 1, 'Received batch');
        $this->assertSame(3, $stock->available_qty);
        $this->assertSame(1, $stock->display_qty);

        $this->assertDatabaseHas('stock_movements', [
            'item_type' => 'showroom_product',
            'item_id' => $product->id,
            'movement_type' => StockMovementType::ShowroomIn->value,
            'quantity' => '3.00',
        ]);
    }

    public function test_khata_upload_private_photo_and_admin_verification_lock(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('khata-photos/page1.jpg', 'fake-image-bytes');

        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $factory = $this->createStaff(UserRole::FactoryManager);
        $sales = $this->createStaff(UserRole::SalesManager);

        $this->actingAs($sales)->get('/erp/khata-logs')->assertForbidden();
        $this->flushSession();

        $khata = KhataLog::query()->create([
            'factory_manager_id' => $factory->id,
            'entry_date' => now('Asia/Dhaka')->toDateString(),
            'category' => 'Mistri Hajira / Labor',
            'short_note' => 'Weekly mistri hajira page 1',
            'total_amount' => '12500.00',
            'photo_urls' => ['khata-photos/page1.jpg'],
            'is_verified_by_admin' => false,
        ]);

        // Factory and Admin can view private khata photo; Sales gets 403
        $this->actingAs($sales)->get(route('erp.khata.photo', ['khataLog' => $khata->id, 'index' => 0]))->assertForbidden();
        $this->flushSession();
        $this->actingAs($factory)->get(route('erp.khata.photo', ['khataLog' => $khata->id, 'index' => 0]))->assertOk();
        $this->flushSession();

        $this->assertTrue(Gate::forUser($factory)->allows('update', $khata));
        $this->assertFalse(Gate::forUser($factory)->allows('verify', $khata));

        Livewire::actingAs($admin)
            ->test(ViewKhataLog::class, ['record' => $khata->getRouteKey()])
            ->callAction('verify_khata')
            ->assertHasNoActionErrors();

        $khata->refresh();
        $this->assertTrue($khata->is_verified_by_admin);
        $this->assertSame($admin->id, $khata->verified_by_id);
        $this->assertFalse(Gate::forUser($factory)->allows('update', $khata));
    }

    public function test_petty_cash_and_visitor_leads_for_showroom_manager(): void
    {
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);

        $this->actingAs($sales)->get('/erp/showroom-expenses')->assertForbidden();
        $this->flushSession();
        $this->actingAs($sales)->get('/erp/visitor-leads')->assertForbidden();
        $this->flushSession();

        Livewire::actingAs($showroom)
            ->test(CreateShowroomExpense::class)
            ->fillForm([
                'expense_date' => now('Asia/Dhaka')->toDateString(),
                'expense_head' => 'Guest Tea & Snacks',
                'amount' => '450.00',
                'notes' => 'Client hospitality',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('showroom_expenses', [
            'showroom_manager_id' => $showroom->id,
            'expense_head' => 'Guest Tea & Snacks',
            'amount' => '450.00',
        ]);

        // Reject invalid phone in visitor lead
        Livewire::actingAs($showroom)
            ->test(CreateVisitorLead::class)
            ->fillForm([
                'visitor_name' => 'Walk-in Guest',
                'phone' => '12345',
                'interested_model' => 'Royal Sofa',
            ])
            ->call('create')
            ->assertHasFormErrors(['phone']);

        Livewire::actingAs($showroom)
            ->test(CreateVisitorLead::class)
            ->fillForm([
                'visitor_name' => 'Walk-in Guest',
                'phone' => '01911223344',
                'interested_model' => 'Royal Sofa',
                'follow_up_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('visitor_leads', [
            'visitor_name' => 'Walk-in Guest',
            'phone' => '01911223344',
        ]);
    }
}
