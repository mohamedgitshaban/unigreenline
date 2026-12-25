<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\ProductUnitService;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\Concerns\MarksOrdersReady;
use Tests\TestCase;

/**
 * An order line says which batches its stock left, in the smallest unit: a sale drawn only from opened (loose) packs,
 * from cartons and loose packs together, or from two batches shows every batch with what it gave, and what they gave
 * adds up to what was sold.
 */
class SaleBatchesInPacksTest extends TestCase
{
    use EnsuresLedgerAccounts, MarksOrdersReady, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    private Unit $pack;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 10000000]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 0]);
        $this->pack = Unit::factory()->recycle($this->tenant)->create(['name' => 'Pack']);
        $carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        // A carton of 10 packs; stock is counted in cartons and loose packs.
        app(ProductUnitService::class)->sync($this->product, [['unit_id' => $this->pack->id], ['unit_id' => $carton->id, 'contains' => 10]]);
        foreach (['1200' => 'Asset', '4100' => 'Revenue', '2300' => 'Liability'] as $code => $type) {
            Account::factory()->recycle($this->tenant)->create(['code' => $code, 'type' => $type]);
        }
        $this->ensureLedgerAccounts($this->tenant);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_a_sale_drawn_only_from_loose_packs_names_its_batch(): void
    {
        $this->stock('LOOSE-1', '2027-06-30', 0, 7);

        $id = $this->sell(5);

        $batches = $this->lineBatches($id);
        $this->assertCount(1, $batches);
        $this->assertSame('LOOSE-1', $batches[0]['batch_no']);
        $this->assertSame(5, $batches[0]['qty_base']);
        $this->assertSame(0, $batches[0]['qty_cartons']);
        $this->assertSame(5, $batches[0]['qty_packs']);
    }

    public function test_a_sale_of_cartons_and_loose_packs_is_reported_in_the_smallest_unit(): void
    {
        // 3 cartons = 30 packs; 25 are sold, leaving 5 loose packs, so the ledger moves -3 cartons and +5 packs.
        $this->stock('CARTONS-1', '2027-06-30', 3, 0);

        $id = $this->sell(25);

        $batches = $this->lineBatches($id);
        $this->assertCount(1, $batches);
        $this->assertSame(25, $batches[0]['qty_base']);
        $this->assertSame(2, $batches[0]['qty_cartons']);
        $this->assertSame(5, $batches[0]['qty_packs']);
    }

    public function test_a_sale_from_two_batches_lists_both_and_they_add_up_to_what_was_sold(): void
    {
        $this->stock('EARLY', '2027-03-31', 0, 4);
        $this->stock('LATE', '2027-09-30', 5, 0);

        $id = $this->sell(10);

        $batches = collect($this->lineBatches($id))->keyBy('batch_no');
        $this->assertSame(['EARLY', 'LATE'], $batches->keys()->sort()->values()->all());
        $this->assertSame(4, $batches['EARLY']['qty_base']);
        $this->assertSame(6, $batches['LATE']['qty_base']);
        $this->assertSame(10, $batches->sum('qty_base'));
    }

    public function test_the_invoice_lines_report_the_same_batches(): void
    {
        $this->stock('LOOSE-1', '2027-06-30', 0, 7);
        $id = $this->sell(5);
        $invoiceId = Invoice::query()->where('so_id', $id)->value('id');

        $this->getJson("/api/v1/invoices/{$invoiceId}/lines")
            ->assertOk()
            ->assertJsonPath('data.0.batches.0.batch_no', 'LOOSE-1')
            ->assertJsonPath('data.0.batches.0.qty_base', 5);
    }

    /**
     * Places, prepares and invoices an order for this many packs, and returns its id.
     */
    private function sell(int $packs): string
    {
        $id = $this->order($packs)->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        return $id;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function lineBatches(string $orderId): array
    {
        return $this->getJson("/api/v1/sales-orders/{$orderId}/lines")->assertOk()->json('data.0.batches');
    }

    private function order(int $packs): TestResponse
    {
        return $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => $this->paymentMethodId($this->tenant),
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'unit_id' => $this->pack->id, 'qty' => $packs]],
        ]);
    }

    private function stock(string $batchNo, string $expiresOn, int $cartons, int $loosePacks): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])
            ->receivedOn('2026-06-01')->expiringOn($expiresOn)->withQtyCartons($cartons)
            ->create(['batch_no' => $batchNo, 'qty_packs' => $loosePacks, 'cost_per_carton' => 100]);
    }
}
