<?php

namespace Modules\Inventory\Tests\Feature\Http\Products;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Services\ProductUnitService;
use Tests\TestCase;

/**
 * GET /products/{id}/units lists every unit a product can be bought, stocked and sold in, largest first. One entry
 * means the product has a single unit; more than one means it is packed in several.
 */
class ProductUnitsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Unit $packet;

    private Unit $package;

    private Unit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->packet = Unit::factory()->recycle($this->tenant)->create(['name' => 'Packet']);
        $this->package = Unit::factory()->recycle($this->tenant)->create(['name' => 'Package']);
        $this->carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
    }

    public function test_lists_every_unit_of_a_multi_unit_product_largest_first(): void
    {
        $this->actingAsRole('Warehouse Manager');
        $product = $this->productWithLadder(['pack_selling_price' => 2]);

        $this->getJson("/api/v1/products/{$product->id}/units")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.unit_id', $this->carton->id)
            ->assertJsonPath('data.0.name', 'Carton')
            ->assertJsonPath('data.0.contains', null)
            ->assertJsonPath('data.0.base_qty', 30)
            ->assertJsonPath('data.0.is_base_unit', false)
            ->assertJsonPath('data.0.is_stock_unit', true)
            ->assertJsonPath('data.1.name', 'Package')
            ->assertJsonPath('data.1.contains', 3)
            ->assertJsonPath('data.1.base_qty', 10)
            ->assertJsonPath('data.1.selling_price', '20.00')
            ->assertJsonPath('data.2.name', 'Packet')
            ->assertJsonPath('data.2.contains', 10)
            ->assertJsonPath('data.2.base_qty', 1)
            ->assertJsonPath('data.2.is_base_unit', true)
            ->assertJsonPath('data.2.is_stock_unit', false)
            ->assertJsonPath('data.2.selling_price', '2.00')
            ->assertJsonPath('meta.multi_unit', true)
            ->assertJsonPath('meta.carton_qty', 30);
    }

    public function test_lists_the_one_unit_of_a_single_unit_product(): void
    {
        $this->actingAsRole('Warehouse Manager');
        $product = $this->productWithLadder(levels: [['unit_id' => $this->packet->id]]);

        $this->getJson("/api/v1/products/{$product->id}/units")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Packet')
            ->assertJsonPath('data.0.base_qty', 1)
            ->assertJsonPath('data.0.is_base_unit', true)
            ->assertJsonPath('data.0.is_stock_unit', true)
            ->assertJsonPath('meta.multi_unit', false)
            ->assertJsonPath('meta.carton_qty', 1);
    }

    public function test_lists_the_pack_unit_of_a_product_that_has_no_ladder_yet(): void
    {
        $this->actingAsRole('Warehouse Manager');
        $product = Product::factory()->recycle($this->tenant)->create(['pack_unit_id' => $this->packet->id, 'carton_qty' => 1]);

        $this->getJson("/api/v1/products/{$product->id}/units")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.unit_id', $this->packet->id)
            ->assertJsonPath('data.0.name', 'Packet')
            ->assertJsonPath('data.0.base_qty', 1)
            ->assertJsonPath('data.0.is_stock_unit', true)
            ->assertJsonPath('meta.multi_unit', false);
    }

    public function test_returns_404_for_a_product_of_another_company(): void
    {
        $this->actingAsRole('Warehouse Manager');
        $product = Product::factory()->create();

        $this->getJson("/api/v1/products/{$product->id}/units")->assertNotFound();
    }

    public function test_returns_401_without_a_token(): void
    {
        $product = $this->productWithLadder();

        $this->getJson("/api/v1/products/{$product->id}/units")->assertUnauthorized();
    }

    public function test_returns_403_for_a_role_that_cannot_view_products(): void
    {
        $this->actingAsRole('HR Manager');
        $product = $this->productWithLadder();

        $this->getJson("/api/v1/products/{$product->id}/units")->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{unit_id: string, contains?: int}>|null  $levels  Defaults to Packet → Package (10) → Carton (3).
     */
    private function productWithLadder(array $attributes = [], ?array $levels = null): Product
    {
        $product = Product::factory()->recycle($this->tenant)->create($attributes + ['pack_unit_id' => $this->packet->id]);

        app(ProductUnitService::class)->sync($product, $levels ?? [
            ['unit_id' => $this->packet->id],
            ['unit_id' => $this->package->id, 'contains' => 10],
            ['unit_id' => $this->carton->id, 'contains' => 3],
        ]);

        return $product->fresh();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
