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
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * What a return does to an invoice that is already (partly) paid, or was never billed: only what the customer still
 * owes is taken off receivables, anything beyond it is credit the customer has with us, and a return can never credit
 * more than the invoice billed.
 */
class ReturnCreditTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 100000, 'balance' => 0]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 10]);
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(10)->create(['batch_no' => 'B1', 'cost_per_carton' => 50]);
        $this->ensureLedgerAccounts($this->tenant);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_goods_returned_from_a_paid_invoice_become_customer_credit_instead_of_a_negative_receivable(): void
    {
        [$invoiceId, $lineId] = $this->sale();
        $this->postJson("/api/v1/invoices/{$invoiceId}/collect")->assertCreated();

        $this->postJson("/api/v1/invoices/{$invoiceId}/returns", ['type' => 'Sales Return', 'restocked' => true, 'lines' => [['line_id' => $lineId, 'qty' => 1]]])->assertCreated();

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'paid' => '440.00', 'returned_total' => '110.00', 'balance' => '0.00', 'status' => 'paid']);
        $this->assertSame('110.00', $this->customer->fresh()->credit_balance);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
        $this->assertSame('0.00', $this->balanceOf('1200'));
        $this->assertSame('110.00', $this->balanceOf('2500'));
        $this->assertDatabaseHas('customer_credits', ['customer_id' => $this->customer->id, 'amount' => '110.00', 'payment_method_id' => null, 'reference' => 'RET-000001']);
    }

    public function test_only_what_is_still_owed_comes_off_receivables_and_the_rest_is_customer_credit(): void
    {
        [$invoiceId, $lineId] = $this->sale();
        $this->postJson("/api/v1/invoices/{$invoiceId}/collect", ['amount' => 200])->assertCreated();

        $this->postJson("/api/v1/invoices/{$invoiceId}/returns", ['type' => 'Sales Return', 'restocked' => true, 'lines' => [['line_id' => $lineId, 'qty' => 3]]])->assertCreated();

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'paid' => '200.00', 'returned_total' => '330.00', 'balance' => '0.00', 'status' => 'paid']);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
        $this->assertSame('90.00', $this->customer->fresh()->credit_balance);
        $this->assertSame('0.00', $this->balanceOf('1200'));
        $this->assertSame('90.00', $this->balanceOf('2500'));
    }

    public function test_an_invoice_returned_in_full_before_anything_was_paid_is_not_called_paid(): void
    {
        [$invoiceId] = $this->sale();

        $this->postJson("/api/v1/invoices/{$invoiceId}/returns", ['type' => 'Sales Return', 'restocked' => true, 'return_all' => true])->assertCreated();

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'paid' => '0.00', 'returned_total' => '440.00', 'balance' => '0.00', 'status' => 'returned']);
        $this->assertSame('0.00', $this->customer->fresh()->credit_balance);
        $this->assertDatabaseCount('customer_credits', 0);
    }

    public function test_a_return_noted_against_an_invoice_is_applied_to_it(): void
    {
        [$invoiceId] = $this->sale();

        // The credit is the invoice's price for the carton plus its VAT, not the amount that was typed.
        $this->postJson('/api/v1/returns', ['invoice_id' => $invoiceId, 'product_id' => $this->product->id, 'type' => 'Damaged', 'qty' => 1, 'unit' => 'Carton', 'amount' => 100])
            ->assertCreated()
            ->assertJsonPath('data.amount', '100.00')
            ->assertJsonPath('data.tax_amount', '10.00');

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'returned_total' => '110.00', 'balance' => '330.00', 'status' => 'outstanding']);
        $this->assertSame('330.00', $this->customer->fresh()->balance);
        $this->assertSame('330.00', $this->balanceOf('1200'));
    }

    public function test_a_return_cannot_take_back_more_than_the_invoice_billed(): void
    {
        [$invoiceId] = $this->sale();

        $this->postJson('/api/v1/returns', ['invoice_id' => $invoiceId, 'product_id' => $this->product->id, 'type' => 'Damaged', 'qty' => 5, 'unit' => 'Carton', 'amount' => 500])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['qty']);

        $this->assertDatabaseCount('returns', 0);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'returned_total' => '0.00', 'balance' => '440.00']);
    }

    public function test_goods_returned_from_a_free_goods_invoice_credit_nothing(): void
    {
        $invoice = Invoice::factory()->recycle([$this->tenant, $this->customer])->create(['subtotal' => 0, 'tax_amount' => 0, 'total' => 0, 'balance' => 0, 'status' => 'paid']);
        $batchesBefore = InventoryBatch::query()->where('batch_no', 'B1')->value('qty_cartons');
        $goodsBack = ['invoice_id' => $invoice->id, 'type' => 'Sales Return', 'qty' => 2, 'unit' => 'Carton', 'restocked' => true, 'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'batch_no' => 'B1'];

        $this->postJson('/api/v1/returns', $goodsBack + ['amount' => 1000])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->assertSame($batchesBefore, InventoryBatch::query()->where('batch_no', 'B1')->value('qty_cartons'));

        $this->postJson('/api/v1/returns', $goodsBack + ['amount' => 0])->assertCreated();
        $this->assertSame($batchesBefore + 2, InventoryBatch::query()->where('batch_no', 'B1')->value('qty_cartons'));
        $this->assertSame('0.00', $this->balanceOf('1200'));
        $this->assertSame('0.00', $this->balanceOf('4100'));
    }

    /**
     * A credit sale of 4 cartons at 100 plus 10% VAT: 440, owed by the customer.
     *
     * @return array{0: string, 1: string} The invoice id and its one line's id.
     */
    private function sale(): array
    {
        $order = $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => null,
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 4, 'unit' => 'Carton', 'unit_price' => 100]],
        ])->assertCreated()->json('data');

        $invoiceId = $this->getJson("/api/v1/sales-orders/{$order['id']}/invoices")->json('data.0.id');

        return [$invoiceId, $this->getJson("/api/v1/invoices/{$invoiceId}/lines")->json('data.0.id')];
    }

    private function balanceOf(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->first()->balance;
    }
}
