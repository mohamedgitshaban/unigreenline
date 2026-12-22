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
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\ProductUnitService;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\Concerns\MarksOrdersReady;
use Tests\TestCase;

/**
 * A sale takes exactly what was ordered, in the unit it was ordered in: 250 bottles from 240 shekaras of 200 bottles
 * leave 238 shekaras and 150 loose bottles, and the stock ledger reads "250 Bottle" instead of "2 Pack".
 */
class PackLevelSalesTest extends TestCase
{
    use EnsuresLedgerAccounts, MarksOrdersReady, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    private Unit $bottle;

    private Unit $carton;

    private Unit $shekara;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 10000000]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 0]);
        $this->bottle = Unit::factory()->recycle($this->tenant)->create(['name' => 'Bottle']);
        $this->carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        $this->shekara = Unit::factory()->recycle($this->tenant)->create(['name' => 'Shekara']);
        // Bottle 1 → Carton 20 bottles → Shekara 10 cartons = 200 bottles, the unit the stock is counted in.
        app(ProductUnitService::class)->sync($this->product, [
            ['unit_id' => $this->bottle->id],
            ['unit_id' => $this->carton->id, 'contains' => 20],
            ['unit_id' => $this->shekara->id, 'contains' => 10],
        ]);
        foreach (['1200' => 'Asset', '4100' => 'Revenue', '2300' => 'Liability'] as $code => $type) {
            Account::factory()->recycle($this->tenant)->create(['code' => $code, 'type' => $type]);
        }
        $this->ensureLedgerAccounts($this->tenant);
        $this->actingAsRole('Sales Rep');
    }

    public function test_250_bottles_from_240_shekaras_take_250_bottles_not_two_whole_shekaras(): void
    {
        $batch = $this->stock(240, ['cost_per_carton' => 400]);

        $id = $this->order([['unit_id' => $this->bottle->id, 'qty' => 250, 'unit_price' => 10]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $this->assertSame(238, $batch->fresh()->qty_cartons);
        $this->assertSame(150, $batch->fresh()->qty_packs);

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();
        $this->assertSame($this->bottle->id, $movement->unit_id);
        $this->assertEquals(-250, $movement->unit_qty);
        $this->assertSame($id, $movement->reference_id);
        // 250 of the 200-bottle shekara's 400 cost: 250 × 400 / 200.
        $this->assertSame('500.00', $this->balance('5100'));
    }

    public function test_a_second_sale_finishes_the_opened_shekara_before_opening_another(): void
    {
        $batch = $this->stock(240);

        foreach ([250, 100] as $bottles) {
            $id = $this->order([['unit_id' => $this->bottle->id, 'qty' => $bottles, 'unit_price' => 10]])->assertCreated()->json('data.id');
            $this->markOrderReady($id);
            $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();
        }

        // 48000 − 350 = 47650 bottles = 238 shekaras and 50 bottles.
        $this->assertSame(238, $batch->fresh()->qty_cartons);
        $this->assertSame(50, $batch->fresh()->qty_packs);
    }

    public function test_a_line_in_the_stock_unit_is_recorded_in_that_unit(): void
    {
        $batch = $this->stock(240);

        $id = $this->order([['unit_id' => $this->shekara->id, 'qty' => 3, 'unit_price' => 100]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();
        $this->assertSame(237, $batch->fresh()->qty_cartons);
        $this->assertSame(0, $batch->fresh()->qty_packs);
        $this->assertSame(-3, $movement->qty_cartons);
        $this->assertSame($this->shekara->id, $movement->unit_id);
        $this->assertEquals(-3, $movement->unit_qty);
    }

    public function test_a_middle_unit_is_counted_in_bottles(): void
    {
        $batch = $this->stock(10);

        // 25 cartons of 20 bottles = 500 bottles = 2 shekaras and 100 bottles.
        $id = $this->order([['unit_id' => $this->carton->id, 'qty' => 25, 'unit_price' => 100]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $this->assertSame(7, $batch->fresh()->qty_cartons);
        $this->assertSame(100, $batch->fresh()->qty_packs);
        $this->assertEquals(-25, StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole()->unit_qty);
    }

    public function test_a_plain_pack_line_takes_that_many_packs_and_is_shown_in_packs(): void
    {
        $batch = $this->stock(10);

        $id = $this->order([['unit' => 'Pack', 'qty' => 5, 'unit_price' => 10]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();
        $this->assertSame(9, $batch->fresh()->qty_cartons);
        $this->assertSame(195, $batch->fresh()->qty_packs);
        $this->assertNull($movement->unit_id);
        $this->assertEquals(-5, $movement->unit_qty);
    }

    public function test_a_plain_carton_line_takes_whole_cartons_and_records_no_unit(): void
    {
        $batch = $this->stock(10);

        $id = $this->order([['unit' => 'Carton', 'qty' => 2, 'unit_price' => 100]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();
        $this->assertSame(8, $batch->fresh()->qty_cartons);
        $this->assertSame(0, $batch->fresh()->qty_packs);
        $this->assertSame(-2, $movement->qty_cartons);
        $this->assertNull($movement->unit_id);
        $this->assertNull($movement->unit_qty);
    }

    public function test_the_whole_stock_can_be_ordered_in_bottles_but_not_one_more(): void
    {
        $this->stock(240);

        $this->order([['unit_id' => $this->bottle->id, 'qty' => 48001, 'unit_price' => 10]])
            ->assertUnprocessable()
            ->assertJsonPath('shortfalls.0.needed', 48001)
            ->assertJsonPath('shortfalls.0.available', 48000)
            ->assertJsonPath('shortfalls.0.unit', 'pack');
        $this->order([['unit_id' => $this->bottle->id, 'qty' => 48000, 'unit_price' => 10]])->assertCreated();
    }

    public function test_loose_bottles_alone_can_fill_an_order(): void
    {
        $batch = $this->stock(0, ['qty_packs' => 150]);

        $id = $this->order([['unit_id' => $this->bottle->id, 'qty' => 150, 'unit_price' => 10]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $this->assertTrue($batch->fresh()->isEmpty());
    }

    public function test_free_quantity_comes_out_of_gift_stock_in_the_same_unit(): void
    {
        $paid = $this->stock(5);
        $gift = $this->stock(5, ['is_free_gift' => true, 'cost_per_carton' => 0]);

        $id = $this->order([['unit_id' => $this->bottle->id, 'qty' => 250, 'free_qty' => 30, 'unit_price' => 10]])->assertCreated()->json('data.id');
        $this->markOrderReady($id);
        $this->putJson("/api/v1/sales-orders/{$id}/status", ['status' => 'invoiced'])->assertOk();

        $this->assertSame(3, $paid->fresh()->qty_cartons);
        $this->assertSame(150, $paid->fresh()->qty_packs);
        $this->assertSame(4, $gift->fresh()->qty_cartons);
        $this->assertSame(170, $gift->fresh()->qty_packs);
    }

    public function test_editing_a_draft_keeps_checking_stock_in_packs(): void
    {
        $this->stock(1);
        $id = $this->order([['unit_id' => $this->bottle->id, 'qty' => 150, 'unit_price' => 10]])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/sales-orders/{$id}", ['lines' => [
            ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'unit_id' => $this->bottle->id, 'qty' => 201, 'unit_price' => 10],
        ]])->assertUnprocessable()->assertJsonPath('shortfalls.0.unit', 'pack');

        $this->putJson("/api/v1/sales-orders/{$id}", ['lines' => [
            ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'unit_id' => $this->bottle->id, 'qty' => 200, 'unit_price' => 10],
        ]])->assertOk();
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function order(array $lines): TestResponse
    {
        $lines = array_map(fn (array $line) => ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id] + $line, $lines);

        return $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => $this->paymentMethodId($this->tenant),
            'lines' => $lines,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function stock(int $cartons, array $attributes = []): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons($cartons)->create($attributes);
    }

    private function balance(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->firstOrFail()->balance;
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        $this->warehouse->users()->attach($user);
        Sanctum::actingAs($user);

        return $user;
    }
}
