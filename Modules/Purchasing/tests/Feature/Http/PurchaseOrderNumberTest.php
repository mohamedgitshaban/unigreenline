<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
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
 * A purchase order carries the company's own PO number, and each of its lines can name the batch the goods will arrive as.
 */
class PurchaseOrderNumberTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Supplier $supplier;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->supplier = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Interpharma']);
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Main Warehouse']);
        $this->product = Product::factory()->recycle($this->tenant)->create(['sku' => 'IP-1']);
        $this->ensureLedgerAccounts($this->tenant);
        $this->actingAsRole('Administrator');
    }

    public function test_an_order_is_created_with_a_po_number_and_a_batch_number_on_its_line(): void
    {
        $id = $this->postJson('/api/v1/purchase-orders', $this->orderBody(['po_number' => 'PO-77', 'lines' => [$this->lineBody(['batch_no' => 'LOT-9'])]]))
            ->assertCreated()
            ->assertJsonPath('data.po_number', 'PO-77')
            ->json('data.id');

        $this->getJson("/api/v1/purchase-orders/{$id}/lines")->assertOk()->assertJsonPath('data.0.batch_no', 'LOT-9');
    }

    public function test_a_po_number_is_unique_within_the_company_but_another_company_may_use_it(): void
    {
        PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['po_number' => 'PO-77']);
        PurchaseOrder::factory()->create(['po_number' => 'PO-88']);

        $this->postJson('/api/v1/purchase-orders', $this->orderBody(['po_number' => 'PO-77']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('po_number');
        $this->postJson('/api/v1/purchase-orders', $this->orderBody(['po_number' => 'PO-88']))->assertCreated();
    }

    public function test_an_order_can_keep_its_po_number_when_edited_but_not_take_anothers(): void
    {
        $mine = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['po_number' => 'PO-1']);
        PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['po_number' => 'PO-2']);

        $this->putJson("/api/v1/purchase-orders/{$mine->id}", ['po_number' => 'PO-1', 'notes' => 'edited'])->assertOk()->assertJsonPath('data.po_number', 'PO-1');
        $this->putJson("/api/v1/purchase-orders/{$mine->id}", ['po_number' => 'PO-2'])->assertUnprocessable()->assertJsonValidationErrors('po_number');
    }

    public function test_orders_can_be_found_by_their_po_number(): void
    {
        $wanted = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['po_number' => 'PO-1234']);
        PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['po_number' => 'PO-9999']);

        $this->getJson('/api/v1/purchase-orders?search=PO-1234')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $wanted->id);
    }

    public function test_receiving_uses_the_batch_the_line_was_ordered_with_when_none_is_given(): void
    {
        $line = $this->pricedOrderLine('LOT-9');
        $this->postJson("/api/v1/purchase-orders/{$line->po_id}/receive", ['receipts' => [['line_id' => $line->id, 'exp_date' => '2028-01-31']]])->assertOk();

        $this->assertDatabaseHas('inventory_batches', ['product_id' => $this->product->id, 'batch_no' => 'LOT-9']);
    }

    public function test_a_batch_given_at_receipt_wins_over_the_planned_one(): void
    {
        $line = $this->pricedOrderLine('LOT-9');
        $this->postJson("/api/v1/purchase-orders/{$line->po_id}/receive", ['receipts' => [['line_id' => $line->id, 'batch_no' => 'LOT-10', 'exp_date' => '2028-01-31']]])->assertOk();

        $this->assertDatabaseHas('inventory_batches', ['batch_no' => 'LOT-10']);
        $this->assertDatabaseMissing('inventory_batches', ['batch_no' => 'LOT-9']);
    }

    public function test_receiving_a_line_that_has_no_batch_anywhere_is_refused(): void
    {
        $line = $this->pricedOrderLine(null);

        $this->postJson("/api/v1/purchase-orders/{$line->po_id}/receive", ['receipts' => [['line_id' => $line->id, 'exp_date' => '2028-01-31']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('receipts.0.batch_no');

        $this->assertDatabaseCount('inventory_batches', 0);
    }

    public function test_the_import_keeps_the_po_number_in_its_own_column_and_names_the_batch_from_its_column(): void
    {
        $csv = "PO Number,Supplier,Product Code,Quantity,Cost Per Unit,Delivery Date,Batch Number\nMO-1,Interpharma,IP-1,10,5.5,2025-03-31,LOT-7\n";

        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', $csv)])->assertOk()->assertJsonPath('created', 1);

        $order = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('MO-1', $order->po_number);
        $this->assertSame('LOT-7', $order->lines()->firstOrFail()->batch_no);
        $this->assertSame(10, InventoryBatch::query()->where('batch_no', 'LOT-7')->firstOrFail()->qty_cartons);

        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', $csv)])->assertOk()->assertJsonPath('skipped', 1);
        $this->assertDatabaseCount('purchase_orders', 1);
    }

    public function test_an_import_row_with_no_batch_number_uses_the_po_number_as_the_batch(): void
    {
        $csv = "PO Number,Supplier,Product Code,Quantity,Cost Per Unit,Delivery Date\nMO-2,Interpharma,IP-1,4,5,2025-03-31\n";

        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', $csv)])->assertOk();

        $this->assertDatabaseHas('inventory_batches', ['batch_no' => 'MO-2']);
        $this->assertSame('MO-2', PurchaseOrder::query()->firstOrFail()->lines()->firstOrFail()->batch_no);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function orderBody(array $overrides = []): array
    {
        return $overrides + ['supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id, 'lines' => [$this->lineBody()]];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function lineBody(array $overrides = []): array
    {
        return $overrides + ['product_id' => $this->product->id, 'qty_cartons' => 10, 'cost_per_carton' => 100];
    }

    private function pricedOrderLine(?string $plannedBatch): PurchaseOrderLine
    {
        $order = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['subtotal' => 1000, 'total' => 1000]);

        return PurchaseOrderLine::factory()->for($order, 'purchaseOrder')->create([
            'product_id' => $this->product->id, 'qty_cartons' => 10, 'cost_per_carton' => 100, 'total' => 1000, 'batch_no' => $plannedBatch,
        ]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
