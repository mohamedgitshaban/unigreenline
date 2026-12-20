<?php

namespace Modules\Analytics\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * The sentence that names each step of a product's story follows `Accept-Language`; the names inside it are the company's own.
 */
class LocalizedProductLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_names_each_step_in_the_language_asked_for_with_the_company_names_untouched(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Owner');
        Sanctum::actingAs($user);

        $product = Product::factory()->recycle($tenant)->create();
        $main = Warehouse::factory()->recycle($tenant)->create(['name' => 'Main']);
        $branch = Warehouse::factory()->recycle($tenant)->create(['name' => 'Branch']);
        $po = PurchaseOrder::factory()->recycle($tenant)->create([
            'supplier_id' => Supplier::factory()->recycle($tenant)->create(['name' => 'Acme'])->id, 'warehouse_id' => $main->id,
            'status' => 'received', 'stock_added' => true, 'order_date' => '2026-01-01', 'received_date' => '2026-01-05',
        ]);
        $po->lines()->create(['product_id' => $product->id, 'qty_cartons' => 50, 'cost_per_carton' => 20, 'total' => 1000]);
        Transfer::factory()->recycle($tenant)->create([
            'product_id' => $product->id, 'from_warehouse_id' => $main->id, 'to_warehouse_id' => $branch->id, 'qty_cartons' => 20, 'transfer_date' => '2026-01-10',
        ]);

        $this->getJson("/api/v1/products/{$product->id}/lifecycle")
            ->assertOk()
            ->assertJsonPath('data.events.*.title', ['Purchase order raised with Acme', 'Received into Main', 'Transferred Main → Branch']);

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/products/{$product->id}/lifecycle")
            ->assertOk()
            ->assertJsonPath('data.events.*.title', ['تم إصدار أمر شراء لدى Acme', 'تم الاستلام في Main', 'تم النقل من Main إلى Branch'])
            ->assertJsonPath('data.events.*.type', ['purchase_ordered', 'purchase_received', 'transfer']);
    }
}
