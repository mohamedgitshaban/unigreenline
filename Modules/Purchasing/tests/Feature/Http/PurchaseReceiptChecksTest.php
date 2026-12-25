<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\TenantSetting;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * What a receipt has to get right before stock and the books are touched: the dates on the goods (nothing already
 * expired, nothing made in the future, made before it expires) and the supplier's invoice, which has to be for what
 * was ordered, within the company's tolerance, and not one already booked from the same supplier.
 */
class PurchaseReceiptChecksTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Supplier $supplier;

    private PurchaseOrder $po;

    private PurchaseOrderLine $line;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-23 10:00:00');

        $this->tenant = Tenant::factory()->create();
        $this->supplier = Supplier::factory()->recycle($this->tenant)->create();
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $product = Product::factory()->recycle($this->tenant)->create();
        $this->po = PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier, $warehouse])->create(['subtotal' => 500, 'tax_amount' => 70, 'total' => 570]);
        $this->line = PurchaseOrderLine::factory()->for($this->po, 'purchaseOrder')->create(['product_id' => $product->id, 'qty_cartons' => 5, 'cost_per_carton' => 100, 'total' => 500]);
        Account::factory()->recycle($this->tenant)->create(['code' => '1300', 'type' => 'Asset']);
        Account::factory()->recycle($this->tenant)->create(['code' => '1400', 'type' => 'Asset']);
        Account::factory()->recycle($this->tenant)->create(['code' => '2100', 'type' => 'Liability']);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);
    }

    public function test_goods_that_expire_today_or_before_cannot_be_received(): void
    {
        foreach (['2026-12-23', '2026-12-01'] as $expired) {
            $this->receive(['receipts' => [$this->receipt(['exp_date' => $expired])]])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['receipts.0.exp_date']);
        }

        $this->assertFalse($this->po->fresh()->stock_added);
        $this->assertDatabaseCount('inventory_batches', 0);

        $this->receive(['receipts' => [$this->receipt(['exp_date' => '2026-12-24'])]])->assertOk();
    }

    public function test_goods_cannot_have_been_made_in_the_future_or_after_they_expire(): void
    {
        $this->receive(['receipts' => [$this->receipt(['mfg_date' => '2026-12-24'])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['receipts.0.mfg_date']);

        $this->receive(['receipts' => [$this->receipt(['mfg_date' => '2027-12-31', 'exp_date' => '2027-06-30'])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['receipts.0.mfg_date']);

        $this->receive(['receipts' => [$this->receipt(['mfg_date' => '2026-12-23'])]])->assertOk();
    }

    public function test_free_gifts_are_held_to_the_same_dates(): void
    {
        $gift = ['product_id' => $this->line->product_id, 'qty' => 1, 'batch_no' => 'GIFT-1', 'exp_date' => '2026-12-01'];

        $this->receive(['receipts' => [$this->receipt()], 'free_gifts' => [$gift]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['free_gifts.0.exp_date']);

        $this->receive(['receipts' => [$this->receipt()], 'free_gifts' => [['exp_date' => '2027-06-30', 'mfg_date' => '2027-01-01'] + $gift]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['free_gifts.0.mfg_date']);
    }

    public function test_a_line_cannot_go_into_an_existing_batch_at_a_different_cost(): void
    {
        // The batch B-1 is already in this warehouse at 40 a carton; the order buys it at 100.
        $this->batchAlreadyInTheWarehouse(40);

        $response = $this->receive(['receipts' => [$this->receipt()]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['receipts.0.batch_no']);

        $message = $response->json('errors')['receipts.0.batch_no'][0];
        $this->assertStringContainsString('40', $message);
        $this->assertStringContainsString('100', $message);

        $this->assertFalse($this->po->fresh()->stock_added);
        $this->assertSame(3, InventoryBatch::query()->where('batch_no', 'B-1')->value('qty_cartons'));
        $this->assertSame('0.00', Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1300')->value('balance'));
    }

    public function test_a_line_at_the_cost_the_batch_already_has_tops_it_up(): void
    {
        $this->batchAlreadyInTheWarehouse(100);

        $this->receive(['receipts' => [$this->receipt()]])->assertOk();

        $this->assertSame(8, InventoryBatch::query()->where('batch_no', 'B-1')->value('qty_cartons'));
    }

    public function test_a_supplier_invoice_for_far_more_than_the_order_is_refused_naming_both_amounts(): void
    {
        $response = $this->receive(['receipts' => [$this->receipt()], 'invoice_data' => ['invoice_no' => 'S-1', 'amount' => '9999.00']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_data.amount']);

        $this->assertStringContainsString('9,999.00', $response->json('errors')['invoice_data.amount'][0]);
        $this->assertStringContainsString('570.00', $response->json('errors')['invoice_data.amount'][0]);
        $this->assertFalse($this->po->fresh()->stock_added);
        $this->assertDatabaseCount('inventory_batches', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_a_supplier_invoice_for_exactly_the_order_total_is_accepted(): void
    {
        $this->receive(['receipts' => [$this->receipt()], 'invoice_data' => ['invoice_no' => 'S-1', 'amount' => '570.00']])->assertOk();

        $this->assertDatabaseHas('purchase_orders', ['id' => $this->po->id, 'supplier_invoice_amount' => '570.00']);
    }

    public function test_the_company_tolerance_decides_how_far_off_an_invoice_may_be(): void
    {
        TenantSetting::query()->updateOrCreate(['tenant_id' => $this->tenant->id], ['supplier_invoice_tolerance_pct' => 2]);

        // 2% of 570 is 11.40.
        $this->receive(['receipts' => [$this->receipt()], 'invoice_data' => ['invoice_no' => 'S-1', 'amount' => '581.41']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_data.amount']);

        $this->receive(['receipts' => [$this->receipt()], 'invoice_data' => ['invoice_no' => 'S-1', 'amount' => '581.40']])->assertOk();
    }

    public function test_an_invoice_number_already_booked_from_the_same_supplier_is_refused(): void
    {
        PurchaseOrder::factory()->recycle([$this->tenant, $this->supplier])->create(['supplier_invoice_no' => 'S-77', 'status' => 'received', 'stock_added' => true]);

        $this->receive(['receipts' => [$this->receipt()], 'invoice_data' => ['invoice_no' => 'S-77', 'amount' => '570.00']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_data.invoice_no']);

        $this->assertFalse($this->po->fresh()->stock_added);
    }

    public function test_the_same_invoice_number_from_another_supplier_is_fine(): void
    {
        PurchaseOrder::factory()->recycle([$this->tenant])->create(['supplier_invoice_no' => 'S-77', 'status' => 'received', 'stock_added' => true]);

        $this->receive(['receipts' => [$this->receipt()], 'invoice_data' => ['invoice_no' => 'S-77', 'amount' => '570.00']])->assertOk();
    }

    private function batchAlreadyInTheWarehouse(float $costPerCarton): InventoryBatch
    {
        return InventoryBatch::factory()->withQtyCartons(3)->create([
            'tenant_id' => $this->tenant->id, 'product_id' => $this->line->product_id, 'warehouse_id' => $this->po->warehouse_id,
            'batch_no' => 'B-1', 'cost_per_carton' => $costPerCarton,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function receipt(array $overrides = []): array
    {
        return $overrides + ['line_id' => $this->line->id, 'batch_no' => 'B-1', 'exp_date' => '2027-12-31'];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function receive(array $payload)
    {
        return $this->postJson("/api/v1/purchase-orders/{$this->po->id}/receive", $payload);
    }
}
