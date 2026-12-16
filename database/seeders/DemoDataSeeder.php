<?php

namespace Database\Seeders;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\RawMaterial;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Models\VisitorLead;
use App\Services\InventoryService;
use App\Services\OrderWorkflowService;
use App\Services\SequenceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoDataSeeder cannot be executed in a production environment.');
        }

        $this->call(RoleAndAdminSeeder::class);

        $showroom = User::firstOrCreate(
            ['email' => 'showroom@rahimaenterprise.local'],
            [
                'name' => 'Showroom Manager',
                'phone' => '01700000002',
                'password' => Hash::make('Showroom@1234!'),
                'role' => UserRole::ShowroomManager,
                'designation' => 'Showroom Operations Lead',
                'status' => UserStatus::Active,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ]
        );
        $showroom->syncRoles([UserRole::ShowroomManager->value]);

        $sales = User::firstOrCreate(
            ['email' => 'sales@rahimaenterprise.local'],
            [
                'name' => 'Sales Manager',
                'phone' => '01700000003',
                'password' => Hash::make('Sales@1234!'),
                'role' => UserRole::SalesManager,
                'designation' => 'Senior Sales Executive',
                'status' => UserStatus::Active,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ]
        );
        $sales->syncRoles([UserRole::SalesManager->value]);

        $factory = User::firstOrCreate(
            ['email' => 'factory@rahimaenterprise.local'],
            [
                'name' => 'Factory Manager',
                'phone' => '01700000004',
                'password' => Hash::make('Factory@1234!'),
                'role' => UserRole::FactoryManager,
                'designation' => 'Factory & Store Head',
                'status' => UserStatus::Active,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ]
        );
        $factory->syncRoles([UserRole::FactoryManager->value]);

        $catalogData = [
            [
                'model_code' => 'SOFA-101',
                'model_name' => 'Nordic Teak 3-Seater Sofa',
                'category' => 'Sofa',
                'standard_price' => '42000.00',
                'default_wood_type' => 'Segun / Teak',
                'default_polish_color' => 'Natural Lacquer',
                'stock' => 3,
            ],
            [
                'model_code' => 'BED-201',
                'model_name' => 'Minimalist King Platform Bed',
                'category' => 'Bed',
                'standard_price' => '58000.00',
                'default_wood_type' => 'Segun / Teak',
                'default_polish_color' => 'Teak Gloss',
                'stock' => 2,
            ],
            [
                'model_code' => 'DIN-301',
                'model_name' => '6-Chair Segun Dining Set',
                'category' => 'Dining Set',
                'standard_price' => '68000.00',
                'default_wood_type' => 'Segun / Teak',
                'default_polish_color' => 'Dark Walnut',
                'stock' => 1,
            ],
            [
                'model_code' => 'WRD-401',
                'model_name' => '3-Door Sliding Wardrobe',
                'category' => 'Wardrobe',
                'standard_price' => '49500.00',
                'default_wood_type' => 'Mahogany',
                'default_polish_color' => 'Antique Matte',
                'stock' => 2,
            ],
        ];

        $products = [];
        foreach ($catalogData as $row) {
            $stockQty = $row['stock'];
            unset($row['stock']);

            $product = ProductCatalog::firstOrCreate(
                ['model_code' => $row['model_code']],
                array_merge($row, ['is_active' => true])
            );

            ShowroomStock::firstOrCreate(
                ['product_id' => $product->id],
                ['available_qty' => $stockQty, 'display_qty' => 1]
            );

            $products[] = $product;
        }

        if (RawMaterial::query()->count() === 0) {
            $inv = app(InventoryService::class);
            $teak = RawMaterial::query()->create([
                'name' => 'Chittagong Segun Timber',
                'category' => 'Wood / Kath',
                'unit' => 'CFT',
                'current_stock' => '0.00',
                'low_stock_threshold' => '15.00',
            ]);
            $inv->rawMaterialStockIn($factory, $teak, '45.00', 'Initial yard stock');

            $nails = RawMaterial::query()->create([
                'name' => '2-Inch Steel Perak',
                'category' => 'Hardware / Perak-Hinge',
                'unit' => 'KG',
                'current_stock' => '0.00',
                'low_stock_threshold' => '8.00',
            ]);
            $inv->rawMaterialStockIn($factory, $nails, '6.00', 'Low stock demo item');
        }

        if (Customer::query()->count() === 0) {
            $customer = Customer::query()->create([
                'customer_code' => app(SequenceService::class)->nextCustomerCode(),
                'full_name' => 'Rafiqul Islam',
                'primary_phone' => '01711223344',
                'alt_phone' => '01811223344',
                'email' => 'rafiqul@example.com',
                'created_by_id' => $sales->id,
            ]);

            $customer2 = Customer::query()->create([
                'customer_code' => app(SequenceService::class)->nextCustomerCode(),
                'full_name' => 'Nusrat Jahan',
                'primary_phone' => '01822334455',
                'email' => 'nusrat@example.com',
                'created_by_id' => $sales->id,
            ]);

            if (Order::query()->count() === 0) {
                $workflow = app(OrderWorkflowService::class);

                // INV-0001: Approved factory order
                $approvedOrder = $workflow->createOrder($sales, [
                    'customer_id' => $customer->id,
                    'fulfillment_source' => FulfillmentSource::Factory->value,
                    'expected_delivery_date' => now()->addDays(14)->toDateString(),
                    'delivery_location' => 'House 14, Road 6, Block C, Banani, Dhaka',
                    'discount' => '2000.00',
                    'delivery_charge' => '1500.00',
                    'advance_paid' => '20000.00',
                    'advance_payment_method' => PaymentMethod::Bkash->value,
                    'advance_reference_note' => 'BK-DEMO-101',
                    'items' => [
                        [
                            'product_id' => $products[0]->id,
                            'quantity' => 1,
                            'unit_price' => $products[0]->standard_price,
                            'wood_type' => 'Shegun',
                            'polish_color' => $products[0]->default_polish_color,
                            'custom_notes' => 'Beige linen cushion fabric',
                        ],
                    ],
                ]);
                $workflow->verifyPayment($showroom, $approvedOrder);
                $workflow->approveOrder($showroom, $approvedOrder);

                // INV-0002: Pending approval showroom-stock order
                $workflow->createOrder($sales, [
                    'customer_id' => $customer->id,
                    'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
                    'expected_delivery_date' => now()->addDays(5)->toDateString(),
                    'delivery_location' => 'House 14, Road 6, Block C, Banani, Dhaka',
                    'discount' => '0.00',
                    'delivery_charge' => '1000.00',
                    'advance_paid' => '15000.00',
                    'advance_payment_method' => PaymentMethod::Cash->value,
                    'items' => [
                        [
                            'product_id' => $products[1]->id,
                            'quantity' => 1,
                            'unit_price' => $products[1]->standard_price,
                            'wood_type' => 'Shegun',
                            'polish_color' => $products[1]->default_polish_color,
                        ],
                    ],
                ]);

                // INV-0003: Delivered ALL PAID showroom-stock order
                $deliveredOrder = $workflow->createOrder($sales, [
                    'customer_id' => $customer2->id,
                    'fulfillment_source' => FulfillmentSource::ShowroomStock->value,
                    'expected_delivery_date' => now()->subDays(1)->toDateString(),
                    'delivery_location' => 'House 22, Road 3, Dhanmondi, Dhaka',
                    'discount' => '0.00',
                    'delivery_charge' => '1500.00',
                    'advance_paid' => '25000.00',
                    'advance_payment_method' => PaymentMethod::Bank->value,
                    'items' => [
                        [
                            'product_id' => $products[2]->id,
                            'quantity' => 1,
                            'unit_price' => $products[2]->standard_price,
                        ],
                    ],
                ]);
                $workflow->verifyPayment($showroom, $deliveredOrder);
                $deliveredOrder = $workflow->approveOrder($showroom, $deliveredOrder);
                $workflow->markDelivered($showroom, $deliveredOrder, [
                    'delivery_method' => DeliveryMethod::CompanyVan->value,
                    'driver_name' => 'Salam',
                    'due_payment_method' => PaymentMethod::Nagad->value,
                    'full_due_confirmed' => true,
                ]);
            }
        }

        if (ShowroomExpense::query()->count() === 0) {
            ShowroomExpense::query()->create([
                'showroom_manager_id' => $showroom->id,
                'expense_date' => now('Asia/Dhaka')->toDateString(),
                'expense_head' => 'Guest Tea & Snacks',
                'amount' => '650.00',
                'notes' => 'Client hospitality',
            ]);
        }

        if (KhataLog::query()->count() === 0) {
            KhataLog::query()->create([
                'factory_manager_id' => $factory->id,
                'entry_date' => now('Asia/Dhaka')->toDateString(),
                'category' => 'Mistri Hajira / Labor',
                'short_note' => 'Daily carpenter wages',
                'total_amount' => '4500.00',
                'photo_urls' => [],
                'is_verified_by_admin' => false,
            ]);
        }

        if (VisitorLead::query()->count() === 0) {
            VisitorLead::query()->create([
                'showroom_manager_id' => $showroom->id,
                'visitor_name' => 'Imran Hossain',
                'phone' => '01911002233',
                'interested_model' => 'Nordic Teak 3-Seater Sofa',
                'notes' => 'Asked for custom olive fabric option',
                'follow_up_date' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            ]);
        }
    }
}
