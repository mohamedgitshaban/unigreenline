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
use Tests\TestCase;

/**
 * A product's pack unit is one of the company's units, sent as its id in `pack_unit`: it is stored with the product
 * and comes back as the whole unit, whether or not the product has a packaging ladder.
 */
class ProductPackUnitTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private ProductCategory $category;

    private Unit $vial;

    private Unit $bottle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->category = ProductCategory::factory()->recycle($this->tenant)->create();
        $this->vial = Unit::factory()->recycle($this->tenant)->create(['name' => 'Vial']);
        $this->bottle = Unit::factory()->recycle($this->tenant)->create(['name' => 'Bottle']);
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Warehouse Manager');
        Sanctum::actingAs($user);
    }

    public function test_a_product_created_with_a_pack_unit_and_a_carton_quantity_stores_both(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.pack_unit.id', $this->vial->id)
            ->assertJsonPath('data.pack_unit.name', 'Vial')
            ->assertJsonPath('data.pack_unit.active', true)
            ->assertJsonPath('data.carton_qty', 12)
            ->json('data.id');

        $this->assertDatabaseHas('products', ['id' => $id, 'pack_unit_id' => $this->vial->id, 'pack_unit' => 'Vial', 'carton_qty' => 12]);
        $this->getJson("/api/v1/products/{$id}")->assertOk()->assertJsonPath('data.pack_unit.id', $this->vial->id);
    }

    public function test_a_products_list_shows_each_pack_unit(): void
    {
        $this->postJson('/api/v1/products', $this->payload(['name' => 'In vials']))->assertCreated();
        $this->postJson('/api/v1/products', $this->payload(['name' => 'In bottles', 'pack_unit' => $this->bottle->id]))->assertCreated();

        $units = collect($this->getJson('/api/v1/products?sort_by=name&sort_dir=asc')->assertOk()->json('data'))->pluck('pack_unit.name', 'name');

        $this->assertSame(['In bottles' => 'Bottle', 'In vials' => 'Vial'], $units->all());
    }

    public function test_updating_the_pack_unit_stores_it_and_leaves_the_carton_quantity(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/v1/products/{$id}", ['pack_unit' => $this->bottle->id])
            ->assertOk()
            ->assertJsonPath('data.pack_unit.id', $this->bottle->id)
            ->assertJsonPath('data.pack_unit.name', 'Bottle')
            ->assertJsonPath('data.carton_qty', 12);

        $this->assertDatabaseHas('products', ['id' => $id, 'pack_unit_id' => $this->bottle->id, 'pack_unit' => 'Bottle']);
    }

    public function test_updating_other_fields_keeps_the_pack_unit(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/v1/products/{$id}", ['carton_qty' => 24, 'name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.pack_unit.id', $this->vial->id)
            ->assertJsonPath('data.carton_qty', 24);
    }

    public function test_a_packaging_ladder_without_a_pack_unit_uses_its_smallest_unit(): void
    {
        $carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        $payload = collect($this->payload())->except(['pack_unit', 'carton_qty'])->all() + ['units' => [['unit_id' => $this->vial->id], ['unit_id' => $carton->id, 'contains' => 6]]];

        $this->postJson('/api/v1/products', $payload)
            ->assertCreated()
            ->assertJsonPath('data.pack_unit.id', $this->vial->id)
            ->assertJsonPath('data.carton_qty', 6);
    }

    public function test_renaming_a_unit_renames_it_on_its_products(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/v1/units/{$this->vial->id}", ['name' => 'Ampoule'])->assertOk();

        $this->assertDatabaseHas('products', ['id' => $id, 'pack_unit' => 'Ampoule']);
        $this->getJson("/api/v1/products/{$id}")->assertJsonPath('data.pack_unit.name', 'Ampoule');
    }

    public function test_a_unit_that_is_not_the_companys_or_does_not_exist_is_refused(): void
    {
        $foreign = Unit::factory()->create();
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        foreach (['Vial', 'not-a-unit', $foreign->id] as $unit) {
            $this->postJson('/api/v1/products', $this->payload(['pack_unit' => $unit]))->assertUnprocessable()->assertJsonValidationErrors('pack_unit');
            $this->putJson("/api/v1/products/{$id}", ['pack_unit' => $unit])->assertUnprocessable()->assertJsonValidationErrors('pack_unit');
        }

        $this->assertDatabaseHas('products', ['id' => $id, 'pack_unit_id' => $this->vial->id]);
    }

    public function test_a_product_needs_a_pack_unit_or_a_packaging_ladder(): void
    {
        $this->postJson('/api/v1/products', collect($this->payload())->except('pack_unit')->all())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pack_unit');
    }

    public function test_a_unit_that_a_product_is_packed_in_cannot_be_deleted(): void
    {
        $this->postJson('/api/v1/products', $this->payload())->assertCreated();
        $admin = User::factory()->recycle($this->tenant)->create();
        $admin->assignRole('Administrator');
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/units/{$this->vial->id}")->assertConflict();
        $this->deleteJson("/api/v1/units/{$this->bottle->id}")->assertNoContent();
    }

    public function test_a_product_saved_with_only_a_unit_name_is_linked_to_the_companys_unit_of_that_name(): void
    {
        $known = Product::factory()->recycle([$this->tenant, $this->category])->create(['pack_unit' => 'Vial']);
        $new = Product::factory()->recycle([$this->tenant, $this->category])->create(['pack_unit' => 'Sachet']);

        $this->assertSame($this->vial->id, $known->pack_unit_id);
        $this->assertSame('Sachet', Unit::query()->findOrFail($new->pack_unit_id)->name);
        $this->assertSame($this->tenant->id, Unit::query()->findOrFail($new->pack_unit_id)->tenant_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'category_id' => $this->category->id,
            'name' => 'Hoof Care Plus',
            'pack_unit' => $this->vial->id,
            'carton_qty' => 12,
            'pack_cost_price' => 214.4,
            'pack_selling_price' => 720,
            'min_stock_cartons' => 0,
            'reorder_level' => 0,
            'discount_pct' => 0,
            'tax_pct' => 0,
            'active' => true,
        ];
    }
}
