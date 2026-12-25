<?php

namespace Modules\Inventory\Tests\Feature\Http\Products;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\Unit;
use Tests\TestCase;

/**
 * A product's packaging is only its units, smallest first: the first is its pack unit and the size of the last is its
 * carton. A product may be packed in one unit alone.
 */
class ProductPackUnitTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private ProductCategory $category;

    private Unit $vial;

    private Unit $bottle;

    private Unit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->category = ProductCategory::factory()->recycle($this->tenant)->create();
        $this->vial = Unit::factory()->recycle($this->tenant)->create(['name' => 'Vial']);
        $this->bottle = Unit::factory()->recycle($this->tenant)->create(['name' => 'Bottle']);
        $this->carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Warehouse Manager');
        Sanctum::actingAs($user);
    }

    public function test_the_pack_unit_and_the_carton_size_are_read_from_the_units_and_not_stored_on_the_product(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.pack_unit.id', $this->vial->id)
            ->assertJsonPath('data.pack_unit.name', 'Vial')
            ->assertJsonPath('data.pack_unit.active', true)
            ->assertJsonPath('data.carton_qty', 12)
            ->json('data.id');

        $this->assertFalse(Schema::hasColumn('products', 'pack_unit'));
        $this->assertFalse(Schema::hasColumn('products', 'pack_unit_id'));
        $this->assertFalse(Schema::hasColumn('products', 'carton_qty'));
        $this->assertDatabaseHas('product_units', ['product_id' => $id, 'unit_id' => $this->vial->id, 'position' => 0, 'base_qty' => 1]);
        $this->assertDatabaseHas('product_units', ['product_id' => $id, 'unit_id' => $this->carton->id, 'position' => 1, 'contains' => 12, 'base_qty' => 12]);
        $this->getJson("/api/v1/products/{$id}")->assertOk()->assertJsonPath('data.pack_unit.id', $this->vial->id);
    }

    public function test_a_product_can_be_packed_in_one_unit_alone(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload(['units' => [['unit_id' => $this->bottle->id]]]))
            ->assertCreated()
            ->assertJsonPath('data.pack_unit.id', $this->bottle->id)
            ->assertJsonPath('data.carton_qty', 1)
            ->assertJsonPath('data.selling_price', '720.00')
            ->assertJsonCount(1, 'data.units')
            ->json('data.id');

        $this->assertDatabaseCount('product_units', 1);
        $this->getJson("/api/v1/products/{$id}/units")->assertOk()->assertJsonPath('meta.multi_unit', false)->assertJsonPath('data.0.is_stock_unit', true);
    }

    public function test_a_products_list_shows_each_pack_unit(): void
    {
        $this->postJson('/api/v1/products', $this->payload(['name' => 'In vials']))->assertCreated();
        $this->postJson('/api/v1/products', $this->payload(['name' => 'In bottles', 'units' => [['unit_id' => $this->bottle->id], ['unit_id' => $this->carton->id, 'contains' => 6]]]))->assertCreated();

        $units = collect($this->getJson('/api/v1/products?sort_by=name&sort_dir=asc')->assertOk()->json('data'))->pluck('pack_unit.name', 'name');

        $this->assertSame(['In bottles' => 'Bottle', 'In vials' => 'Vial'], $units->all());
    }

    public function test_sending_new_units_changes_the_pack_unit_and_the_carton_size(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/v1/products/{$id}", ['units' => [['unit_id' => $this->bottle->id], ['unit_id' => $this->carton->id, 'contains' => 24]]])
            ->assertOk()
            ->assertJsonPath('data.pack_unit.id', $this->bottle->id)
            ->assertJsonPath('data.pack_unit.name', 'Bottle')
            ->assertJsonPath('data.carton_qty', 24);
    }

    public function test_updating_other_fields_keeps_the_units(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/v1/products/{$id}", ['name' => 'Renamed', 'pack_unit' => $this->bottle->id, 'carton_qty' => 99])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.pack_unit.id', $this->vial->id)
            ->assertJsonPath('data.carton_qty', 12);
    }

    public function test_renaming_a_unit_renames_it_on_its_products(): void
    {
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/v1/units/{$this->vial->id}", ['name' => 'Ampoule'])->assertOk();

        $this->getJson("/api/v1/products/{$id}")->assertJsonPath('data.pack_unit.name', 'Ampoule');
    }

    public function test_a_unit_that_is_not_the_companys_or_does_not_exist_is_refused(): void
    {
        $foreign = Unit::factory()->create();
        $id = $this->postJson('/api/v1/products', $this->payload())->assertCreated()->json('data.id');

        foreach (['Vial', 'not-a-unit', $foreign->id] as $unit) {
            $this->postJson('/api/v1/products', $this->payload(['units' => [['unit_id' => $unit]]]))->assertUnprocessable()->assertJsonValidationErrors('units.0.unit_id');
            $this->putJson("/api/v1/products/{$id}", ['units' => [['unit_id' => $unit]]])->assertUnprocessable()->assertJsonValidationErrors('units.0.unit_id');
        }

        $this->assertDatabaseHas('product_units', ['product_id' => $id, 'unit_id' => $this->vial->id, 'position' => 0]);
    }

    public function test_a_product_needs_its_units(): void
    {
        $this->postJson('/api/v1/products', collect($this->payload())->except('units')->all())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('units');
    }

    public function test_a_unit_that_a_product_is_packed_in_cannot_be_deleted(): void
    {
        $this->postJson('/api/v1/products', $this->payload(['units' => [['unit_id' => $this->vial->id]]]))->assertCreated();
        $admin = User::factory()->recycle($this->tenant)->create();
        $admin->assignRole('Administrator');
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/units/{$this->vial->id}")->assertConflict();
        $this->deleteJson("/api/v1/units/{$this->bottle->id}")->assertNoContent();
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
            'units' => [['unit_id' => $this->vial->id], ['unit_id' => $this->carton->id, 'contains' => 12]],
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
