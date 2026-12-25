<?php

namespace Modules\Inventory\Tests\Feature\Http\Products;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\Unit;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * A product's brand is its supplier's name: it cannot be typed in, and it follows the supplier.
 */
class ProductBrandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Unit $vial;

    private Unit $carton;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->category = ProductCategory::factory()->recycle($this->tenant)->create();
        $this->vial = Unit::factory()->recycle($this->tenant)->create(['name' => 'Vial']);
        $this->carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Warehouse Manager');
        Sanctum::actingAs($user);
    }

    public function test_a_new_product_takes_the_name_of_its_supplier_as_its_brand_and_ignores_a_typed_one(): void
    {
        $supplier = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Interpharma']);

        $this->postJson('/api/v1/products', $this->payload(['supplier_id' => $supplier->id, 'brand' => 'TEST']))
            ->assertCreated()
            ->assertJsonPath('data.brand', 'Interpharma');
    }

    public function test_a_product_without_a_supplier_has_no_brand(): void
    {
        $this->postJson('/api/v1/products', $this->payload(['brand' => '-']))
            ->assertCreated()
            ->assertJsonPath('data.brand', null);
    }

    public function test_changing_or_removing_the_supplier_changes_the_brand(): void
    {
        $first = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Matrix']);
        $second = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Vetcomed']);
        $product = Product::factory()->recycle([$this->tenant, $this->category])->create(['supplier_id' => $first->id]);

        $this->putJson("/api/v1/products/{$product->id}", ['supplier_id' => $second->id])->assertOk()->assertJsonPath('data.brand', 'Vetcomed');
        $this->putJson("/api/v1/products/{$product->id}", ['supplier_id' => null])->assertOk()->assertJsonPath('data.brand', null);
    }

    public function test_renaming_the_supplier_renames_the_brand_on_its_products(): void
    {
        $supplier = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Cavalvet']);
        $product = Product::factory()->recycle([$this->tenant, $this->category])->create(['supplier_id' => $supplier->id]);
        $other = Product::factory()->recycle([$this->tenant, $this->category])->create(['supplier_id' => null]);

        $supplier->update(['name' => 'Cavalvet Egypt']);

        $this->assertSame('Cavalvet Egypt', $product->fresh()->brand);
        $this->assertNull($other->fresh()->brand);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'category_id' => $this->category->id,
            'name' => 'Product',
            'units' => [['unit_id' => $this->carton->id], ['unit_id' => $this->vial->id, 'contains' => 10]],
            'pack_cost_price' => 5,
            'pack_selling_price' => 8,
        ];
    }
}
