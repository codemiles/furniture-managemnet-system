<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\FactoryReadyStockResource\Pages\ListFactoryReadyStocks;
use App\Models\ActivityLog;
use App\Models\FactoryReadyStock;
use App\Models\ProductCatalog;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class FactoryReadyStockTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('FactoryPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_factory_manager_can_manage_factory_ready_stock_and_all_other_roles_can_view_only(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $factory = $this->createUser(UserRole::FactoryManager, 'fact.ready@rahima.test', '01766000001', 'Factory Lead');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'show.ready@rahima.test', '01766000002', 'Showroom Lead');
        $sales = $this->createUser(UserRole::SalesManager, 'sales.ready@rahima.test', '01766000003', 'Sales Lead');
        $admin = $this->createUser(UserRole::Admin, 'admin.ready@rahima.test', '01766000004', 'Admin Lead');
        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $product = ProductCatalog::query()->create([
            'model_code' => 'F-202',
            'model_name' => 'Royal Dining Set',
            'category' => 'Dining',
            'standard_price' => 42000,
            'default_wood_type' => 'Shegun',
            'default_polish_color' => 'Hand Polish',
            'is_active' => true,
        ]);

        // 1. Factory Manager adds 4 ready units via Livewire
        Livewire::actingAs($factory)
            ->test(ListFactoryReadyStocks::class)
            ->assertSee('Factory Ready Stock')
            ->assertSee('Add Ready Stock')
            ->call('openAddStock')
            ->call('selectAddProduct', $product->id)
            ->set('addQuantity', 4)
            ->set('addWoodType', 'Shegun')
            ->set('addPolishColor', 'Raw / Unpolished')
            ->set('addNotes', 'Ready at Factory Bay 1')
            ->call('saveAddStock')
            ->assertSet('addModalOpen', false)
            ->assertSee('Royal Dining Set')
            ->assertSee('Shegun · Raw / Unpolished')
            ->assertSee('Ready at Factory Bay 1')
            ->assertDontSee('42,000'); // Factory never sees price

        $stock = FactoryReadyStock::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(4, $stock->ready_qty);
        $this->assertSame($factory->id, $stock->updated_by_id);

        $this->assertDatabaseHas('stock_movements', [
            'item_type' => 'factory_ready_product',
            'item_id' => $product->id,
            'quantity' => '4.00',
        ]);
        $this->assertTrue(ActivityLog::query()->where('action_code', 'FACTORY_READY_STOCK_ADDED')->exists());

        // 2. Factory Manager dispatches / reduces 1 unit -> 3 left
        Livewire::actingAs($factory)
            ->test(ListFactoryReadyStocks::class)
            ->call('openReduceStock', $product->id)
            ->set('reduceQuantity', 1)
            ->set('reduceNotes', 'Sent to showroom')
            ->call('saveReduceStock')
            ->assertSet('reduceModalOpen', false);

        $this->assertSame(3, $stock->fresh()->ready_qty);
        $this->assertSame(2, StockMovement::query()->where('item_type', 'factory_ready_product')->count());

        // 3. All other roles (Showroom, Sales, Admin, Super Admin) can VIEW the factory ready stock + price + history,
        //    but CANNOT add or reduce stock (403).
        foreach ([$showroom, $sales, $admin, $superAdmin] as $viewer) {
            $this->flushSession();
            $this->actingAs($viewer)
                ->get('/erp/factory-ready-stocks')
                ->assertOk()
                ->assertSee('Factory Ready Stock')
                ->assertSee('Royal Dining Set')
                ->assertSee('Shegun · Raw / Unpolished')
                ->assertSee('42,000')
                ->assertDontSee('erp-stk-add-btn');

            Livewire::actingAs($viewer)
                ->test(ListFactoryReadyStocks::class)
                ->call('openDetails', $stock->id)
                ->assertSee('Recent factory stock movements')
                ->assertSee('Sent to showroom')
                ->call('openAddStock')
                ->assertForbidden();

            Livewire::actingAs($viewer)
                ->test(ListFactoryReadyStocks::class)
                ->call('openReduceStock', $product->id)
                ->assertForbidden();
        }

        // Service-level authorization guard also blocks non-factory users
        $this->expectException(AuthorizationException::class);
        app(InventoryService::class)->addFactoryReadyStock($showroom, $product, 1);
    }
}
