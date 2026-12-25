<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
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
 * A return noted against an invoice through POST /returns is held to what the invoice sold: never more than was billed
 * less what came back already, only products and batches that are on it, and credited at what the customer paid
 * (price, share of the invoice discount) plus the VAT charged on those units, whatever amount was typed.
 */
class ReturnAgainstInvoiceTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    private InventoryBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 100000, 'balance' => 0]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 10, 'carton_qty' => 10]);
        $this->batch = InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(10)->create(['batch_no' => 'B1', 'cost_per_carton' => 50]);
        $this->ensureLedgerAccounts($this->tenant);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_a_return_of_more_than_was_sold_is_refused(): void
    {
        $invoiceId = $this->sale();

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 5]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['qty']);

        $this->assertDatabaseCount('returns', 0);
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'returned_total' => '0.00']);
    }

    public function test_what_came_back_already_counts_against_what_can_still_come_back(): void
    {
        $invoiceId = $this->sale();

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 3]))->assertCreated();
        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 2]))->assertUnprocessable()->assertJsonValidationErrors(['qty']);
        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 1]))->assertCreated();

        $this->assertDatabaseCount('returns', 2);
        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
    }

    public function test_the_credit_comes_from_the_invoice_line_whatever_amount_was_typed(): void
    {
        $invoiceId = $this->sale();

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 1, 'amount' => 1]))
            ->assertCreated()
            ->assertJsonPath('data.amount', '100.00')
            ->assertJsonPath('data.tax_amount', '10.00');

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'returned_total' => '110.00', 'balance' => '330.00']);
        $this->assertSame('300.00', $this->balanceOf('4100'));
        $this->assertSame('30.00', $this->balanceOf('2300'));
        $this->assertSame('330.00', $this->balanceOf('1200'));
    }

    public function test_no_amount_has_to_be_typed_for_an_invoice_return(): void
    {
        $invoiceId = $this->sale();
        $payload = $this->goodsBack($invoiceId, ['qty' => 1]);
        unset($payload['amount']);

        $this->postJson('/api/v1/returns', $payload)->assertCreated()->assertJsonPath('data.amount', '100.00');
    }

    public function test_packs_of_a_line_sold_in_cartons_are_credited_and_restocked_pro_rata(): void
    {
        $invoiceId = $this->sale();

        // 5 of the carton's 10 packs: half of one carton's 100 and 10 VAT, 25 of its 50 cost.
        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 5, 'unit' => 'Pack']))
            ->assertCreated()
            ->assertJsonPath('data.amount', '50.00')
            ->assertJsonPath('data.tax_amount', '5.00');

        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
        $this->assertSame(5, $this->batch->fresh()->qty_packs);
        $this->assertSame('175.00', $this->balanceOf('5100'));
    }

    public function test_a_product_that_is_not_on_the_invoice_is_refused(): void
    {
        $invoiceId = $this->sale();
        $other = Product::factory()->recycle($this->tenant)->create();

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['product_id' => $other->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id']);

        $this->assertDatabaseCount('returns', 0);
    }

    public function test_a_batch_the_invoice_did_not_take_stock_from_is_refused(): void
    {
        $invoiceId = $this->sale();
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(5)->create(['batch_no' => 'OTHER']);

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['batch_no' => 'OTHER']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['batch_no']);

        $this->assertDatabaseCount('returns', 0);
    }

    public function test_an_invoice_returned_in_odd_pieces_nets_out_to_nothing_with_no_rounding_left_over(): void
    {
        $invoiceId = $this->sale(discount: 33.33);

        foreach ([7, 13, 20] as $packs) {
            $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => $packs, 'unit' => 'Pack']))->assertCreated();
        }

        foreach (['4100', '2300', '1200', '5100'] as $code) {
            $this->assertSame('0.00', $this->balanceOf($code), "account {$code}");
        }
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'returned_total' => '406.67', 'balance' => '0.00', 'status' => 'returned']);
        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
        $this->assertSame(0, $this->batch->fresh()->qty_packs);
    }

    public function test_a_product_sold_on_two_lines_needs_the_line_to_be_named(): void
    {
        $invoiceId = $this->sale(lines: [['qty' => 2, 'unit_price' => 100], ['qty' => 2, 'unit_price' => 120]]);
        $secondLine = collect($this->getJson("/api/v1/invoices/{$invoiceId}/lines")->json('data'))->firstWhere('unit_price', '120.00')['id'];

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 1]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['so_line_id']);

        $this->postJson('/api/v1/returns', $this->goodsBack($invoiceId, ['qty' => 1, 'so_line_id' => $secondLine]))
            ->assertCreated()
            ->assertJsonPath('data.amount', '120.00')
            ->assertJsonPath('data.tax_amount', '12.00');
    }

    /**
     * A credit sale of cartons of the product at 100 (or as given) plus 10% VAT, with an optional flat invoice discount.
     *
     * @param  array<int, array{qty: int, unit_price: float}>  $lines
     * @return string The invoice id.
     */
    private function sale(float $discount = 0, array $lines = [['qty' => 4, 'unit_price' => 100]]): string
    {
        $order = $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => null,
            'invoice_discount' => $discount,
            'lines' => array_map(fn (array $line) => $line + ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'unit' => 'Carton'], $lines),
        ])->assertCreated()->json('data');

        return $this->getJson("/api/v1/sales-orders/{$order['id']}/invoices")->json('data.0.id');
    }

    /**
     * A customer return of the product against the invoice, back into its batch, typed the way a form sends it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function goodsBack(string $invoiceId, array $overrides = []): array
    {
        return $overrides + [
            'invoice_id' => $invoiceId,
            'type' => 'Sales Return',
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'batch_no' => 'B1',
            'restocked' => true,
            'qty' => 1,
            'unit' => 'Carton',
            'amount' => 100,
        ];
    }

    private function balanceOf(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->first()->balance;
    }
}
