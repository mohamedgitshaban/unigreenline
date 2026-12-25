<?php

namespace Modules\Inventory\Tests\Feature\Http;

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
 * What can be sold of a product, per warehouse: regular stock only, loose packs included, nothing expired. Free-gift
 * stock is counted on its own, since only gift lines of a sales order can take it.
 */
class ProductAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-23 10:00:00');
        $this->tenant = Tenant::factory()->create();
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10]);
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_gift_stock_is_not_added_to_what_can_be_sold_and_is_shown_on_its_own(): void
    {
        $this->batch(['qty_cartons' => 1]);
        $this->batch(['qty_cartons' => 3, 'is_free_gift' => true, 'batch_no' => 'GIFT']);

        $this->getJson("/api/v1/products/{$this->product->id}/availability")
            ->assertOk()
            ->assertJsonPath('data.total_available_cartons', 1)
            ->assertJsonPath('data.total_available_base_units', 10)
            ->assertJsonPath('data.total_gift_cartons', 3)
            ->assertJsonPath('data.total_gift_base_units', 30)
            ->assertJsonPath('data.warehouses.0.available_cartons', 1)
            ->assertJsonPath('data.warehouses.0.gift_cartons', 3);
    }

    public function test_loose_packs_count_in_the_base_units(): void
    {
        $this->batch(['qty_cartons' => 9, 'qty_packs' => 5]);

        $this->getJson("/api/v1/products/{$this->product->id}/availability")
            ->assertOk()
            ->assertJsonPath('data.total_available_cartons', 9)
            ->assertJsonPath('data.total_available_base_units', 95)
            ->assertJsonPath('data.warehouses.0.available_base_units', 95);
    }

    public function test_a_batch_holding_only_loose_packs_is_still_available(): void
    {
        $this->batch(['qty_cartons' => 0, 'qty_packs' => 4]);

        $this->getJson("/api/v1/products/{$this->product->id}/availability")
            ->assertOk()
            ->assertJsonPath('data.total_available_cartons', 0)
            ->assertJsonPath('data.total_available_base_units', 4)
            ->assertJsonCount(1, 'data.warehouses');
    }

    public function test_expired_stock_and_stock_expiring_today_are_not_available(): void
    {
        $this->batch(['qty_cartons' => 5, 'exp_date' => '2026-12-23', 'batch_no' => 'TODAY']);
        $this->batch(['qty_cartons' => 5, 'exp_date' => '2026-12-01', 'batch_no' => 'OLD']);
        $this->batch(['qty_cartons' => 2, 'exp_date' => '2026-12-24', 'batch_no' => 'TOMORROW']);

        $this->getJson("/api/v1/products/{$this->product->id}/availability")
            ->assertOk()
            ->assertJsonPath('data.total_available_cartons', 2)
            ->assertJsonPath('data.warehouses.0.nearest_expiry', '2026-12-24');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function batch(array $attributes): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->create($attributes + ['exp_date' => '2027-12-31', 'qty_packs' => 0]);
    }
}
