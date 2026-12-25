<?php

namespace Modules\Inventory\Tests\Feature\Http\Warehouses;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\TestCase;

/**
 * The list the write-off form picks a batch from: GET /warehouses/{id}/batches, the stock still in the warehouse, the
 * soonest to expire first.
 */
class WarehouseBatchListTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10]);
    }

    public function test_the_write_off_form_gets_the_batches_that_hold_stock_soonest_expiry_first_for_any_role_that_may_view_the_warehouse(): void
    {
        $late = $this->batch(['batch_no' => 'LATE', 'qty_cartons' => 4, 'exp_date' => '2028-06-30']);
        $soon = $this->batch(['batch_no' => 'SOON', 'qty_cartons' => 2, 'exp_date' => '2027-03-31']);
        $this->batch(['batch_no' => 'EMPTY', 'qty_cartons' => 0, 'exp_date' => '2027-01-31']);
        $otherWarehouse = Warehouse::factory()->recycle($this->tenant)->create();
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $otherWarehouse])->create(['batch_no' => 'ELSEWHERE', 'qty_cartons' => 9]);

        foreach (['Administrator', 'Warehouse Manager'] as $role) {
            $this->actingAsRole($role);

            $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/batches?per_page=100&sort_by=exp_date&sort_dir=asc&filter[qty_cartons][gt]=0")
                ->assertOk()
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.id', $soon->id)
                ->assertJsonPath('data.1.id', $late->id)
                ->assertJsonPath('data.0.batch_no', 'SOON')
                ->assertJsonPath('data.0.qty_cartons', 2)
                ->assertJsonPath('data.0.product.id', $this->product->id);
        }
    }

    public function test_in_stock_also_lists_a_batch_that_holds_only_loose_packs(): void
    {
        $this->batch(['batch_no' => 'CARTONS', 'qty_cartons' => 3, 'exp_date' => '2027-03-31']);
        $this->batch(['batch_no' => 'LOOSE', 'qty_cartons' => 0, 'qty_packs' => 6, 'exp_date' => '2027-02-28']);
        $this->batch(['batch_no' => 'EMPTY', 'qty_cartons' => 0, 'qty_packs' => 0, 'exp_date' => '2027-01-31']);
        $this->actingAsRole('Administrator');

        $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/batches?in_stock=1&sort_by=exp_date&sort_dir=asc")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.batch_no', 'LOOSE')
            ->assertJsonPath('data.0.qty_packs', 6)
            ->assertJsonPath('data.1.batch_no', 'CARTONS');

        $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/batches?sort_by=exp_date&sort_dir=asc")->assertOk()->assertJsonCount(3, 'data');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function batch(array $attributes): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->create($attributes + ['qty_packs' => 0]);
    }

    private function actingAsRole(string $role): void
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        $this->warehouse->users()->syncWithoutDetaching([$user->id]);
        Sanctum::actingAs($user);
    }
}
