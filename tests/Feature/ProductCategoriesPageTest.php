<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\ProductCategoryResource\Pages\ListProductCategories;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductCategoriesPageTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        $user = User::query()->create([
            'name' => $role->label(),
            'email' => $email,
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => bcrypt('StrongPass@123!'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_role_permissions_and_row_actions_visibility_on_categories_page(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $superAdmin = $this->makeUser(UserRole::SuperAdmin, 'cat-super@example.com');
        $admin = $this->makeUser(UserRole::Admin, 'cat-admin@example.com');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'cat-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'cat-sales@example.com');
        $factory = $this->makeUser(UserRole::FactoryManager, 'cat-factory@example.com');

        ProductCategory::query()->delete();
        ProductCatalog::query()->delete();

        $activeCat = ProductCategory::query()->create(['name' => 'Dining Set', 'is_active' => true]);
        $archivedCat = ProductCategory::query()->create(['name' => 'Old Shelf', 'is_active' => false]);

        ProductCatalog::query()->create([
            'model_code' => 'DIN-101',
            'model_name' => 'Royal Dining',
            'category' => 'Dining Set',
            'standard_price' => 45000,
            'is_active' => true,
        ]);

        // Factory Manager is forbidden
        $this->actingAs($factory)->get('/erp/product-categories')->assertForbidden();

        // Super Admin & Admin see both active + archived, + New, Edit & Archive/Activate
        foreach ([$superAdmin, $admin] as $adminUser) {
            $this->flushSession();
            $this->actingAs($adminUser)
                ->get('/erp/product-categories')
                ->assertOk()
                ->assertSee('Product Categories')
                ->assertSee('Dining Set')
                ->assertSee('Old Shelf')
                ->assertSee('1 model')
                ->assertSee('0 models')
                ->assertSee('erp-cat-new-btn')
                ->assertSee('erp-cat-kebab-btn')
                ->assertSee('Archive')
                ->assertSee('Activate');
        }

        // Showroom Manager & Sales Manager see active only, + New, and NO row actions (clean right alignment)
        foreach ([$showroom, $sales] as $staffUser) {
            $this->flushSession();
            $this->actingAs($staffUser)
                ->get('/erp/product-categories')
                ->assertOk()
                ->assertSee('Product Categories')
                ->assertSee('Dining Set')
                ->assertDontSee('Old Shelf')
                ->assertSee('1 model')
                ->assertSee('erp-cat-new-btn')
                ->assertDontSee('erp-cat-kebab-btn')
                ->assertDontSee('erp-cat-td-actions');

            // Direct Livewire call to toggleActive must be rejected with 403
            Livewire::actingAs($staffUser)
                ->test(ListProductCategories::class)
                ->call('toggleActive', $activeCat->id)
                ->assertForbidden();
        }
    }

    public function test_search_sort_tabs_archive_toggle_and_empty_state(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = $this->makeUser(UserRole::Admin, 'cat-ops@example.com');

        ProductCategory::query()->delete();
        ProductCatalog::query()->delete();

        $bed = ProductCategory::query()->create(['name' => 'Bed', 'is_active' => true]);
        $sofa = ProductCategory::query()->create(['name' => 'Sofa', 'is_active' => true]);
        $wardrobe = ProductCategory::query()->create(['name' => 'Wardrobe', 'is_active' => false]);

        ProductCatalog::query()->create([
            'model_code' => 'SOF-1',
            'model_name' => 'Sofa One',
            'category' => 'Sofa',
            'standard_price' => 30000,
            'is_active' => true,
        ]);
        ProductCatalog::query()->create([
            'model_code' => 'SOF-2',
            'model_name' => 'Sofa Two',
            'category' => 'Sofa',
            'standard_price' => 35000,
            'is_active' => true,
        ]);

        // Status tabs & counts
        Livewire::actingAs($admin)
            ->test(ListProductCategories::class)
            ->assertSeeInOrder(['Bed', 'Sofa', 'Wardrobe'])
            ->call('setSort', 'name_desc')
            ->assertSeeInOrder(['Wardrobe', 'Sofa', 'Bed'])
            ->call('setSort', 'most_models')
            ->assertSeeInOrder(['Sofa', 'Bed', 'Wardrobe'])
            ->call('setStatusTab', 'active')
            ->assertSee('Bed')
            ->assertSee('Sofa')
            ->assertDontSee('Wardrobe')
            ->call('setStatusTab', 'archived')
            ->assertSee('Wardrobe')
            ->assertDontSee('Bed')
            ->call('setStatusTab', 'all')
            ->set('search', 'NoSuchCategoryXYZ')
            ->assertSee('No categories found')
            ->assertSee('+ New Category')
            ->set('search', '')
            ->call('toggleActive', $bed->id);

        $this->assertFalse($bed->fresh()->is_active);
    }
}
