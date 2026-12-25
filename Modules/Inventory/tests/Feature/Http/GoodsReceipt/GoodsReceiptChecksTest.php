<?php

namespace Modules\Inventory\Tests\Feature\Http\GoodsReceipt;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * What a manual receipt has to get right before stock and the books are touched: the dates on the goods (nothing
 * already expired, nothing made in the future), and the cost, which a batch keeps for as long as it exists.
 */
class GoodsReceiptChecksTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-25 10:00:00');

        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10]);
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_goods_that_expire_today_or_before_cannot_be_received(): void
    {
        foreach (['2026-12-25', '2026-12-01'] as $expired) {
            $this->receive(['exp_date' => $expired])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['exp_date']);
        }

        $this->assertDatabaseCount('inventory_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame('0.00', $this->inventoryBalance());

        $this->receive(['exp_date' => '2026-12-26'])->assertCreated();
    }

    public function test_goods_cannot_have_been_made_in_the_future_or_after_they_expire(): void
    {
        $this->receive(['mfg_date' => '2027-01-10', 'exp_date' => '2028-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mfg_date']);

        $this->receive(['mfg_date' => '2028-06-01', 'exp_date' => '2028-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mfg_date']);

        $this->receive(['mfg_date' => '2026-12-25', 'exp_date' => '2028-01-01'])->assertCreated();
    }

    public function test_a_batch_cannot_be_received_again_at_a_different_cost_and_the_message_names_its_cost(): void
    {
        $this->receive(['batch_no' => 'QA2-V1', 'qty_cartons' => 1, 'cost_per_carton' => 300])->assertCreated();

        $this->receive(['batch_no' => 'QA2-V1', 'qty_cartons' => 1, 'cost_per_carton' => 600])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cost_per_carton'])
            ->assertJsonPath('errors.cost_per_carton.0', fn (string $message) => str_contains($message, '300') && str_contains($message, '600') && str_contains($message, 'QA2-V1'));

        $batch = InventoryBatch::query()->where('batch_no', 'QA2-V1')->sole();
        $this->assertSame(1, $batch->qty_cartons);
        $this->assertSame('300.00', $batch->cost_per_carton);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame('300.00', $this->inventoryBalance());
    }

    public function test_a_batch_received_again_at_its_own_cost_keeps_the_books_equal_to_the_batches(): void
    {
        $this->receive(['batch_no' => 'QA2-V1', 'qty_cartons' => 1, 'cost_per_carton' => 300])->assertCreated();
        $this->receive(['batch_no' => 'QA2-V1', 'qty_cartons' => 2, 'cost_per_carton' => '300.00'])->assertCreated();

        $batch = InventoryBatch::query()->where('batch_no', 'QA2-V1')->sole();
        $this->assertSame(3, $batch->qty_cartons);
        $this->assertSame('900.00', $this->inventoryBalance());
        $this->assertEquals($this->inventoryBalance(), $batch->qty_cartons * $batch->cost_per_carton);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function receive(array $overrides = [])
    {
        return $this->postJson('/api/v1/inventory/grn', $overrides + [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'batch_no' => 'BATCH-001',
            'qty_cartons' => 1,
            'cost_per_carton' => 120,
            'exp_date' => '2027-12-31',
        ]);
    }

    private function inventoryBalance(): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1300')->value('balance');
    }
}
