<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\Concerns\MarksOrdersReady;
use Tests\TestCase;

/**
 * Stock past its expiry date is never sold: not offered when an order is placed, not taken when it is invoiced, and a
 * batch that expires between those two steps stops the invoice. A batch is good up to the day before its expiry date.
 */
class ExpiredBatchSalesTest extends TestCase
{
    use EnsuresLedgerAccounts, MarksOrdersReady, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-23 10:00:00');

        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 10000000]);
        // A carton of 10 packs at 10 a pack.
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10, 'pack_selling_price' => 10, 'min_selling_price' => null, 'tax_pct' => 0]);
        $this->ensureLedgerAccounts($this->tenant);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_an_expired_batch_is_skipped_and_the_next_batch_is_sold(): void
    {
        $expired = $this->batch('EXPIRED', '2026-12-01', 10);
        $good = $this->batch('GOOD', '2027-06-30', 5);

        $id = $this->order(3)->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $this->assertSame(10, $expired->fresh()->qty_cartons);
        $this->assertSame(2, $good->fresh()->qty_cartons);
    }

    public function test_stock_that_is_only_expired_cannot_be_ordered(): void
    {
        $this->batch('EXPIRED', '2026-12-01', 10);
        $this->batch('GOOD', '2027-06-30', 2);

        // Counted in packs: the 2 sellable cartons of 10 packs, the expired batch not among them.
        $this->order(3)->assertUnprocessable()->assertJsonPath('shortfalls.0.available', 20);

        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_a_batch_expiring_today_is_already_expired(): void
    {
        $this->batch('TODAY', '2026-12-23', 10);

        $this->order(1)->assertUnprocessable();
    }

    public function test_a_batch_that_expires_between_the_order_and_the_invoice_is_not_invoiced(): void
    {
        $batch = $this->batch('SOON', '2026-12-25', 5);

        $id = $this->order(2)->assertCreated()->json('data.id');
        $this->markOrderReady($id);

        $this->travelTo('2026-12-26 10:00:00');
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertUnprocessable();

        $this->assertSame(5, $batch->fresh()->qty_cartons);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'status' => 'draft', 'stock_deducted' => false]);
    }

    public function test_naming_an_expired_batch_on_a_line_is_refused(): void
    {
        $this->batch('EXPIRED', '2026-12-01', 10);
        $this->batch('GOOD', '2027-06-30', 10);

        $this->order(1, ['batch_no' => 'EXPIRED'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.batch_no']);

        $this->order(1, ['batch_no' => 'GOOD'])->assertCreated();
    }

    private function batch(string $batchNo, string $expiresOn, int $cartons): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])
            ->receivedOn('2026-01-01')->expiringOn($expiresOn)->withQtyCartons($cartons)->create(['batch_no' => $batchNo, 'cost_per_carton' => 50]);
    }

    /**
     * @param  array<string, mixed>  $line  Extra fields for the one line.
     */
    private function order(int $cartons, array $line = [])
    {
        return $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-23',
            'payment_method_id' => null,
            'lines' => [$line + ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => $cartons, 'unit' => 'Carton', 'unit_price' => 100]],
        ]);
    }
}
