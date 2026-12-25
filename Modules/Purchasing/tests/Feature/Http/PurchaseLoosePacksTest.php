<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\ProductUnitService;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * A purchase may be typed in any of the product's units and in any quantity. What does not make whole cartons
 * is kept as loose packs: with 30 packets to the carton, 45 packets are 1 carton and 15 loose packets, and
 * 7 packets are 0 cartons and 7 loose packets.
 */
class PurchaseLoosePacksTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Supplier $supplier;

    private Warehouse $warehouse;

    private Product $product;

    private Unit $packet;

    private Unit $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->supplier = Supplier::factory()->recycle($this->tenant)->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->packet = Unit::factory()->recycle($this->tenant)->create(['name' => 'Packet']);
        $this->package = Unit::factory()->recycle($this->tenant)->create(['name' => 'Package']);
        $carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 0, 'pack_unit_id' => $this->packet->id]);
        app(ProductUnitService::class)->sync($this->product, [
            ['unit_id' => $this->packet->id],
            ['unit_id' => $this->package->id, 'contains' => 10],
            ['unit_id' => $carton->id, 'contains' => 3],
        ]);
        Account::factory()->recycle($this->tenant)->create(['code' => '1300', 'type' => 'Asset']);
        Account::factory()->recycle($this->tenant)->create(['code' => '2100', 'type' => 'Liability']);
    }

    public function test_45_packets_are_stored_as_one_carton_and_fifteen_loose_packets(): void
    {
        $this->actingAsRole('Administrator');

        $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(45, cost: 5)]))
            ->assertCreated()
            ->assertJsonPath('data.total', '225.00');

        $this->assertDatabaseHas('purchase_order_lines', [
            'product_id' => $this->product->id, 'unit_id' => $this->packet->id, 'unit_qty' => 45,
            'qty_cartons' => 1, 'qty_packs' => 15, 'cost_per_carton' => '150.00', 'total' => '225.00',
        ]);
    }

    public function test_a_quantity_below_one_carton_is_stored_as_loose_packs_only(): void
    {
        $this->actingAsRole('Administrator');

        $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(7, cost: 5)]))
            ->assertCreated()
            ->assertJsonPath('data.total', '35.00');

        $this->assertDatabaseHas('purchase_order_lines', [
            'unit_qty' => 7, 'qty_cartons' => 0, 'qty_packs' => 7, 'cost_per_carton' => '150.00', 'total' => '35.00',
        ]);
    }

    public function test_a_whole_number_of_cartons_has_no_loose_packs(): void
    {
        $this->actingAsRole('Administrator');

        $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(60, cost: 5)]))->assertCreated();

        $this->assertDatabaseHas('purchase_order_lines', ['qty_cartons' => 2, 'qty_packs' => 0, 'cost_per_carton' => '150.00']);
    }

    public function test_the_order_lines_list_shows_the_loose_packs(): void
    {
        $this->actingAsRole('Administrator');
        $id = $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(45, cost: 5)]))->assertCreated()->json('data.id');

        $this->getJson("/api/v1/purchase-orders/{$id}/lines")
            ->assertOk()
            ->assertJsonPath('data.0.qty_cartons', 1)
            ->assertJsonPath('data.0.qty_packs', 15);
    }

    public function test_receiving_adds_the_cartons_and_the_loose_packs_to_the_warehouse(): void
    {
        $this->actingAsRole('Administrator');
        $id = $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(45, cost: 5)]))->assertCreated()->json('data.id');
        $lineId = PurchaseOrder::query()->findOrFail($id)->lines()->value('id');

        $this->postJson("/api/v1/purchase-orders/{$id}/receive", [
            'receipts' => [['line_id' => $lineId, 'batch_no' => 'LOOSE-1', 'exp_date' => now()->addYear()->toDateString()]],
        ])->assertOk();

        $batch = InventoryBatch::query()->where('batch_no', 'LOOSE-1')->sole();
        $this->assertSame($this->warehouse->id, $batch->warehouse_id);
        $this->assertSame(1, $batch->qty_cartons);
        $this->assertSame(15, $batch->qty_packs);
        $this->assertSame('150.00', $batch->cost_per_carton);
        $this->assertSame(1, StockMovement::query()->where('batch_id', $batch->id)->where('type', 'purchase_receipt')->sole()->qty_cartons);
        $this->assertSame(15, StockMovement::query()->where('batch_id', $batch->id)->where('type', 'purchase_receipt')->sole()->qty_packs);
        $this->assertEqualsWithDelta(225.0, (float) $this->warehouse->fresh()->stock_value, 0.01);
        $this->assertSame('225.00', Account::query()->where('code', '1300')->first()->balance);
    }

    public function test_loose_packs_received_into_a_batch_that_already_has_some_roll_over_into_a_carton(): void
    {
        $this->actingAsRole('Administrator');
        InventoryBatch::factory()->recycle($this->tenant)->create([
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'batch_no' => 'LOOSE-1',
            'qty_cartons' => 0, 'qty_packs' => 20, 'cost_per_carton' => 150,
        ]);
        $id = $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(15, cost: 5)]))->assertCreated()->json('data.id');

        $this->postJson("/api/v1/purchase-orders/{$id}/receive", [
            'receipts' => [['line_id' => PurchaseOrder::query()->findOrFail($id)->lines()->value('id'), 'batch_no' => 'LOOSE-1', 'exp_date' => now()->addYear()->toDateString()]],
        ])->assertOk();

        $batch = InventoryBatch::query()->where('batch_no', 'LOOSE-1')->sole();
        $this->assertSame(1, $batch->qty_cartons);
        $this->assertSame(5, $batch->qty_packs);
    }

    public function test_pricing_a_line_with_loose_packs_per_carton_counts_the_loose_packs_too(): void
    {
        $this->actingAsRole('Purchasing');
        $id = $this->postJson('/api/v1/purchase-orders', $this->orderPayload([['product_id' => $this->product->id, 'unit_id' => $this->packet->id, 'qty' => 45]]))
            ->assertCreated()->assertJsonPath('data.status', 'pending_pricing')->json('data.id');
        $lineId = PurchaseOrder::query()->findOrFail($id)->lines()->value('id');

        $this->actingAsRole('Administrator');
        $this->putJson("/api/v1/purchase-orders/{$id}/pricing", ['lines' => [['line_id' => $lineId, 'cost_per_carton' => 150]]])
            ->assertOk()
            ->assertJsonPath('data.total', '225.00');

        $this->assertDatabaseHas('purchase_order_lines', ['id' => $lineId, 'qty_cartons' => 1, 'qty_packs' => 15, 'total' => '225.00']);
    }

    public function test_editing_the_order_keeps_loose_packs_on_the_new_lines(): void
    {
        $this->actingAsRole('Administrator');
        $id = $this->postJson('/api/v1/purchase-orders', $this->orderPayload([$this->packetLine(60, cost: 5)]))->assertCreated()->json('data.id');

        $this->putJson("/api/v1/purchase-orders/{$id}", ['lines' => [$this->packetLine(7, cost: 5)]])
            ->assertOk()
            ->assertJsonPath('data.total', '35.00');

        $this->assertDatabaseHas('purchase_order_lines', ['po_id' => $id, 'qty_cartons' => 0, 'qty_packs' => 7]);
        $this->assertDatabaseCount('purchase_order_lines', 1);
    }

    public function test_a_free_gift_in_packets_is_received_as_cartons_and_loose_packs(): void
    {
        $this->actingAsRole('Purchasing');
        $po = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $this->warehouse])->create(['subtotal' => 100, 'tax_amount' => 0, 'total' => 100]);
        $line = $po->lines()->create(['product_id' => $this->product->id, 'qty_cartons' => 1, 'cost_per_carton' => 100, 'total' => 100]);

        $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'receipts' => [['line_id' => $line->id, 'batch_no' => 'PAID-1', 'exp_date' => now()->addYear()->toDateString()]],
            'free_gifts' => [['product_id' => $this->product->id, 'unit_id' => $this->packet->id, 'qty' => 45, 'batch_no' => 'GIFT-1', 'exp_date' => now()->addYear()->toDateString()]],
        ])->assertOk();

        $gift = InventoryBatch::query()->where('batch_no', 'GIFT-1')->sole();
        $this->assertTrue($gift->is_free_gift);
        $this->assertSame(1, $gift->qty_cartons);
        $this->assertSame(15, $gift->qty_packs);
        $this->assertSame('0.00', $gift->cost_per_carton);
    }

    public function test_a_single_unit_product_without_a_ladder_is_bought_by_its_only_unit(): void
    {
        $this->actingAsRole('Administrator');
        $single = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 0, 'carton_qty' => 1, 'pack_unit_id' => $this->packet->id]);

        $this->postJson('/api/v1/purchase-orders', $this->orderPayload([
            ['product_id' => $single->id, 'unit_id' => $this->packet->id, 'qty' => 12, 'cost_per_unit' => 3],
        ]))->assertCreated()->assertJsonPath('data.total', '36.00');

        $this->assertDatabaseHas('purchase_order_lines', ['product_id' => $single->id, 'qty_cartons' => 12, 'qty_packs' => 0, 'cost_per_carton' => '3.00']);
    }

    public function test_a_product_with_a_carton_size_but_no_ladder_is_bought_by_its_pack_unit_into_cartons_and_loose_packs(): void
    {
        $this->actingAsRole('Administrator');
        $plain = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 0, 'carton_qty' => 12, 'pack_unit_id' => $this->packet->id]);

        $this->postJson('/api/v1/purchase-orders', $this->orderPayload([
            ['product_id' => $plain->id, 'unit_id' => $this->packet->id, 'qty' => 20, 'cost_per_unit' => 2],
        ]))->assertCreated()->assertJsonPath('data.total', '40.00');

        $this->assertDatabaseHas('purchase_order_lines', ['product_id' => $plain->id, 'qty_cartons' => 1, 'qty_packs' => 8, 'cost_per_carton' => '24.00']);
    }

    public function test_a_unit_the_product_is_not_packed_in_is_still_rejected(): void
    {
        $this->actingAsRole('Administrator');
        $stranger = Unit::factory()->recycle($this->tenant)->create(['name' => 'Pallet']);

        $this->postJson('/api/v1/purchase-orders', $this->orderPayload([
            ['product_id' => $this->product->id, 'unit_id' => $stranger->id, 'qty' => 5, 'cost_per_unit' => 5],
        ]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.unit_id');

        $this->assertDatabaseCount('purchase_orders', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function packetLine(int $qty, float $cost): array
    {
        return ['product_id' => $this->product->id, 'unit_id' => $this->packet->id, 'qty' => $qty, 'cost_per_unit' => $cost];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function orderPayload(array $lines): array
    {
        return ['supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id, 'lines' => $lines];
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
