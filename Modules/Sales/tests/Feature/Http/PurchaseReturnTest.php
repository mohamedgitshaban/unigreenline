<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;
use Modules\Purchasing\Models\Supplier;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * Goods sent back to a supplier leave inventory at what the batch cost, take the input VAT that was paid on them with
 * them, and are held to what the purchase order they came from actually received. The amount is worked out from the
 * batch, never decided by a user: one that is typed has to be that amount (with or without the VAT), and any other is
 * refused instead of being quietly replaced.
 *
 * The order: 2 cartons of 10 packs at 480 a carton, 14% VAT: 960 of stock, 134.40 of VAT, 1,094.40 owed.
 */
class PurchaseReturnTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Supplier $supplier;

    private Warehouse $warehouse;

    private Product $product;

    private PurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-23 10:00:00');

        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->supplier = Supplier::factory()->recycle($this->tenant)->create(['balance' => 0]);
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10, 'tax_pct' => 14]);
        $this->po = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['subtotal' => 960, 'tax_amount' => 134.40, 'total' => 1094.40]);
        $line = PurchaseOrderLine::factory()->for($this->po, 'purchaseOrder')->create(['product_id' => $this->product->id, 'qty_cartons' => 2, 'cost_per_carton' => 480, 'total' => 960, 'batch_no' => 'B-1']);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/purchase-orders/{$this->po->id}/receive", ['receipts' => [['line_id' => $line->id, 'exp_date' => '2027-12-31']]])->assertOk();
    }

    public function test_a_carton_goes_back_at_the_batch_cost_with_its_input_vat(): void
    {
        $this->sendBack()
            ->assertCreated()
            ->assertJsonPath('data.amount', '480.00')
            ->assertJsonPath('data.tax_amount', '67.20');

        $this->assertSame('480.00', $this->balance('1300'));
        $this->assertSame('67.20', $this->balance('1400'));
        $this->assertSame('547.20', $this->balance('2100'));
        // Receiving the order left the supplier owed 1,094.40 (balance -1,094.40); a carton back takes 547.20 of that away.
        $this->assertSame('-547.20', $this->supplier->fresh()->balance);
        $this->assertDatabaseHas('returns', ['supplier_id' => $this->supplier->id, 'po_id' => $this->po->id, 'amount' => '480.00', 'tax_amount' => '67.20']);
    }

    public function test_an_amount_that_is_not_what_the_goods_cost_is_refused_not_ignored(): void
    {
        $response = $this->sendBack(['amount' => 1000])->assertUnprocessable()->assertJsonValidationErrors(['amount']);

        $message = $response->json('errors.amount.0');
        $this->assertStringContainsString('1,000.00', $message);
        $this->assertStringContainsString('480.00', $message);
        $this->assertStringContainsString('547.20', $message);

        // 547 is not 547.20 either: the amount is exact.
        $this->sendBack(['amount' => 547])->assertUnprocessable()->assertJsonValidationErrors(['amount']);

        $this->assertDatabaseCount('returns', 0);
        $this->assertSame('960.00', $this->balance('1300'));
        $this->assertSame(2, InventoryBatch::query()->where('batch_no', 'B-1')->value('qty_cartons'));
        $this->assertSame('-1094.40', $this->supplier->fresh()->balance);
    }

    public function test_the_amount_may_be_sent_as_what_the_goods_cost_or_with_the_vat_on_it(): void
    {
        $this->sendBack(['amount' => 480])->assertCreated()->assertJsonPath('data.amount', '480.00');
        $this->sendBack(['amount' => '547.20'])->assertCreated()->assertJsonPath('data.amount', '480.00');
    }

    public function test_the_amount_is_not_needed(): void
    {
        $this->sendBack(['amount' => null])->assertCreated()->assertJsonPath('data.amount', '480.00');
    }

    public function test_sending_the_whole_order_back_leaves_no_trace_on_inventory_input_vat_or_the_supplier(): void
    {
        $this->sendBack(['qty' => 1])->assertCreated();
        $this->sendBack(['qty' => 1])->assertCreated();

        foreach (['1300', '1400', '2100'] as $code) {
            $this->assertSame('0.00', $this->balance($code), "Account {$code}");
        }
        $this->assertSame('0.00', $this->supplier->fresh()->balance);
        $this->assertDatabaseMissing('inventory_batches', ['batch_no' => 'B-1']);
    }

    public function test_loose_packs_go_back_at_their_share_of_the_carton_cost(): void
    {
        // 5 of the 10 packs of a carton: 240 of stock, 33.60 of VAT.
        $this->sendBack(['qty' => 5, 'unit' => 'Pack'])
            ->assertCreated()
            ->assertJsonPath('data.amount', '240.00')
            ->assertJsonPath('data.tax_amount', '33.60');

        $batch = InventoryBatch::query()->where('batch_no', 'B-1')->sole();
        $this->assertSame([1, 5], [$batch->qty_cartons, $batch->qty_packs]);
        $this->assertSame('720.00', $this->balance('1300'));
    }

    public function test_more_than_the_order_received_cannot_be_sent_back_even_in_pieces(): void
    {
        $this->sendBack(['qty' => 3])->assertUnprocessable()->assertJsonValidationErrors(['qty']);

        $this->sendBack(['qty' => 1])->assertCreated();
        $this->sendBack(['qty' => 15, 'unit' => 'Pack'])->assertUnprocessable()->assertJsonValidationErrors(['qty']);
        $this->sendBack(['qty' => 10, 'unit' => 'Pack'])->assertCreated();
        $this->sendBack(['qty' => 1, 'unit' => 'Pack'])->assertUnprocessable()->assertJsonValidationErrors(['qty']);
    }

    public function test_stock_that_is_no_longer_there_cannot_be_sent_back(): void
    {
        InventoryBatch::query()->where('batch_no', 'B-1')->update(['qty_cartons' => 1]);

        $this->sendBack(['qty' => 2])->assertUnprocessable()->assertJsonPath('shortfalls.0.available', 10);

        $this->assertSame('960.00', $this->balance('1300'));
    }

    public function test_goods_can_only_go_back_from_a_batch_that_order_received(): void
    {
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->create(['batch_no' => 'OTHER', 'qty_cartons' => 5]);

        $this->sendBack(['batch_no' => 'OTHER'])->assertUnprocessable()->assertJsonValidationErrors(['batch_no']);
    }

    public function test_the_order_must_be_a_received_one_of_the_same_supplier_with_that_product(): void
    {
        $other = Supplier::factory()->recycle($this->tenant)->create();
        $this->sendBack(['supplier_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['po_id']);

        $notReceived = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['stock_added' => false]);
        $this->sendBack(['po_id' => $notReceived->id])->assertUnprocessable()->assertJsonValidationErrors(['po_id']);

        $elsewhere = PurchaseOrder::factory()->create();
        $this->sendBack(['po_id' => $elsewhere->id])->assertUnprocessable()->assertJsonValidationErrors(['po_id']);

        $unrelated = Product::factory()->recycle($this->tenant)->create();
        InventoryBatch::factory()->recycle([$this->tenant, $unrelated, $this->warehouse])->create(['batch_no' => 'U-1', 'qty_cartons' => 5]);
        $this->sendBack(['product_id' => $unrelated->id, 'batch_no' => 'U-1'])->assertUnprocessable()->assertJsonValidationErrors(['product_id']);
    }

    public function test_a_return_without_an_order_is_still_priced_from_the_batch(): void
    {
        $this->sendBack(['po_id' => null])
            ->assertCreated()
            ->assertJsonPath('data.amount', '480.00')
            ->assertJsonPath('data.tax_amount', '67.20');

        $this->assertSame('547.20', $this->balance('2100'));
    }

    /**
     * One carton back to the supplier from the order, unless the test says otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function sendBack(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/returns', $overrides + [
            'type' => 'Purchase Return',
            'supplier_id' => $this->supplier->id,
            'po_id' => $this->po->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'batch_no' => 'B-1',
            'qty' => 1,
            'unit' => 'Carton',
        ]);
    }

    private function balance(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->firstOrFail()->balance;
    }
}
