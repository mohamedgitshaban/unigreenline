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
use Tests\TestCase;

/**
 * An order does not have to come back whole: one of its products can be returned while the others stay sold, and
 * only what that product was sold for is credited.
 *
 * The order: 4 cartons of A at 100 and 2 cartons of B at 200, 10% VAT: 800 + 80 = 880.
 */
class PartialReturnFromOrderTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Warehouse $warehouse;

    private Product $a;

    private Product $b;

    private InventoryBatch $batchA;

    private InventoryBatch $batchB;

    private string $invoiceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($tenant)->create();
        $customer = Customer::factory()->recycle($tenant)->create(['credit_limit' => 100000, 'balance' => 0]);
        $this->a = Product::factory()->recycle($tenant)->create(['tax_pct' => 10, 'carton_qty' => 10]);
        $this->b = Product::factory()->recycle($tenant)->create(['tax_pct' => 10, 'carton_qty' => 10]);
        $this->batchA = InventoryBatch::factory()->recycle([$tenant, $this->a, $this->warehouse])->withQtyCartons(10)->create(['batch_no' => 'A1', 'cost_per_carton' => 50]);
        $this->batchB = InventoryBatch::factory()->recycle([$tenant, $this->b, $this->warehouse])->withQtyCartons(10)->create(['batch_no' => 'B1', 'cost_per_carton' => 80]);
        $this->ensureLedgerAccounts($tenant);

        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);

        $order = $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => null,
            'lines' => [
                ['product_id' => $this->a->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 4, 'unit' => 'Carton', 'unit_price' => 100],
                ['product_id' => $this->b->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 2, 'unit' => 'Carton', 'unit_price' => 200],
            ],
        ])->assertCreated()->json('data');

        $this->invoiceId = $this->getJson("/api/v1/sales-orders/{$order['id']}/invoices")->json('data.0.id');
    }

    public function test_one_product_of_the_order_can_go_back_while_the_other_stays_sold(): void
    {
        $this->assertSame([6, 8], [$this->batchA->fresh()->qty_cartons, $this->batchB->fresh()->qty_cartons]);

        $this->postJson('/api/v1/returns', $this->goodsBack($this->a, 'A1', 1))
            ->assertCreated()
            ->assertJsonPath('data.product.id', $this->a->id)
            ->assertJsonPath('data.amount', '100.00')
            ->assertJsonPath('data.tax_amount', '10.00');

        // A has one carton back on the shelf; B was not touched and is still sold.
        $this->assertSame([7, 8], [$this->batchA->fresh()->qty_cartons, $this->batchB->fresh()->qty_cartons]);
        $this->assertDatabaseHas('invoices', ['id' => $this->invoiceId, 'returned_total' => '110.00', 'balance' => '770.00']);
        $this->assertDatabaseCount('returns', 1);
    }

    public function test_the_invoice_shows_what_can_still_come_back_of_each_line(): void
    {
        $this->postJson('/api/v1/returns', $this->goodsBack($this->a, 'A1', 3))->assertCreated();

        $lines = collect($this->getJson("/api/v1/invoices/{$this->invoiceId}/lines")->assertOk()->json('data'));

        $this->assertEquals(1, $lines->firstWhere('product.id', $this->a->id)['returnable_qty']);
        $this->assertEquals(2, $lines->firstWhere('product.id', $this->b->id)['returnable_qty']);
    }

    public function test_each_product_is_held_to_its_own_quantity_and_both_can_go_back_in_turn(): void
    {
        $this->postJson('/api/v1/returns', $this->goodsBack($this->b, 'B1', 3))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['qty']);

        $this->postJson('/api/v1/returns', $this->goodsBack($this->b, 'B1', 2))->assertCreated()->assertJsonPath('data.amount', '400.00');
        $this->postJson('/api/v1/returns', $this->goodsBack($this->a, 'A1', 4))->assertCreated()->assertJsonPath('data.amount', '400.00');

        $this->assertSame([10, 10], [$this->batchA->fresh()->qty_cartons, $this->batchB->fresh()->qty_cartons]);
        $this->assertDatabaseHas('invoices', ['id' => $this->invoiceId, 'returned_total' => '880.00', 'balance' => '0.00']);
    }

    /**
     * @return array<string, mixed>
     */
    private function goodsBack(Product $product, string $batchNo, int $qty): array
    {
        return [
            'invoice_id' => $this->invoiceId,
            'type' => 'Sales Return',
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'batch_no' => $batchNo,
            'restocked' => true,
            'qty' => $qty,
            'unit' => 'Carton',
        ];
    }
}
