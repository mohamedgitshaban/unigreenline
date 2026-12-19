<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Services\ArAgingReportService;
use Modules\Sales\Services\CreateCollectionService;
use Modules\Sales\Services\ProcessReturnService;
use Modules\Sales\Services\UpdateSalesOrderStatusService;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A cash customer's invoice is money still to be picked up, not debt: it stays open until it is collected, but it
 * never turns overdue, never counts in the debt totals, and collecting it leaves the customer's credit debt alone.
 */
class CashInvoiceAwaitingCollectionTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 600]);
        $this->ensureLedgerAccounts($this->tenant);
    }

    public function test_the_invoice_of_a_delivered_cash_order_is_flagged_cash_and_a_credit_order_is_not(): void
    {
        $cashOrder = $this->orderWithStock('cash');
        $creditOrder = $this->orderWithStock('credit');

        $this->app->make(UpdateSalesOrderStatusService::class)->transition($cashOrder, 'delivered');
        $this->app->make(UpdateSalesOrderStatusService::class)->transition($creditOrder, 'delivered');

        $this->assertDatabaseHas('invoices', ['so_id' => $cashOrder->id, 'payment_method_id' => $this->paymentMethodId($this->tenant), 'status' => 'outstanding']);
        $this->assertDatabaseHas('invoices', ['so_id' => $creditOrder->id, 'payment_method_id' => null]);
    }

    public function test_a_past_due_cash_invoice_stays_outstanding_while_a_credit_invoice_turns_overdue(): void
    {
        $cash = $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'due_date' => now()->subDays(5)]);
        $credit = $this->invoice(['due_date' => now()->subDays(5)]);

        $this->artisan('invoices:flip-overdue')->assertExitCode(0);

        $this->assertSame('outstanding', $cash->fresh()->status);
        $this->assertSame('overdue', $credit->fresh()->status);
    }

    public function test_the_statement_keeps_cash_invoices_out_of_the_debt_and_totals_them_as_awaiting_collection(): void
    {
        $this->actingAsRole('Accountant');
        $this->invoice(['balance' => 300, 'total' => 300, 'status' => 'overdue', 'issued_date' => '2026-11-05']);
        $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 4000, 'total' => 4000, 'issued_date' => '2026-11-06']);
        $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 0, 'paid' => 500, 'total' => 500, 'status' => 'paid', 'issued_date' => '2026-11-07']);

        $this->getJson("/api/v1/customers/{$this->customer->id}/statement?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonPath('data.summary.outstanding_total', '300.00')
            ->assertJsonPath('data.summary.awaiting_collection_total', '4000.00');
    }

    public function test_the_ar_aging_report_leaves_cash_invoices_out_and_reports_them_separately(): void
    {
        $this->invoice(['balance' => 200, 'status' => 'outstanding']);
        $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 900, 'due_date' => now()->subDays(40)]);

        $report = $this->app->make(ArAgingReportService::class)->generate($this->tenant->id);

        $this->assertSame('200.00', $report['grand_total']);
        $this->assertSame('900.00', $report['awaiting_collection_total']);
        $this->assertCount(1, $report['customers']);
    }

    public function test_the_sales_dashboard_counts_only_credit_invoices_as_outstanding_receivables(): void
    {
        $this->actingAsRole('Administrator');
        $this->invoice(['balance' => 250, 'status' => 'overdue', 'due_date' => now()->subDays(3)]);
        $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 4000]);

        $kpis = collect($this->getJson('/api/v1/dashboards/sales')->assertOk()->json('data.kpis'))->keyBy('key');

        $this->assertEquals(250, $kpis['outstanding']['value']);
        $this->assertEquals(250, $kpis['overdue']['value']);
        $this->assertEquals(4000, $kpis['awaiting_collection']['value']);
    }

    public function test_collecting_a_cash_invoice_leaves_the_customers_credit_balance_alone(): void
    {
        $cash = $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 100, 'total' => 100]);
        $credit = $this->invoice(['balance' => 50, 'total' => 50]);
        $collect = $this->app->make(CreateCollectionService::class);

        $collect->create(['invoice_id' => $cash->id, 'amount' => 100, 'payment_method_id' => $this->paymentMethodId($this->tenant)]);
        $this->assertSame('600.00', $this->customer->fresh()->balance);

        $collect->create(['invoice_id' => $credit->id, 'amount' => 50, 'payment_method_id' => $this->paymentMethodId($this->tenant)]);
        $this->assertSame('550.00', $this->customer->fresh()->balance);
    }

    public function test_returning_goods_of_a_cash_invoice_leaves_the_customers_credit_balance_alone(): void
    {
        $cash = $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 100, 'total' => 100]);
        $credit = $this->invoice(['balance' => 100, 'total' => 100]);
        $returns = $this->app->make(ProcessReturnService::class);

        foreach ([$cash, $credit] as $invoice) {
            $returns->process([
                'tenant_id' => $this->tenant->id, 'invoice_id' => $invoice->id, 'customer_id' => $this->customer->id,
                'type' => 'Damaged', 'qty' => 1, 'unit' => 'Pack', 'amount' => 40, 'restocked' => false, 'apply_to_invoice' => true,
            ]);
        }

        // Only the credit invoice's return took 40 off what the customer owes (600 -> 560).
        $this->assertSame('560.00', $this->customer->fresh()->balance);
        $this->assertSame('60.00', $cash->fresh()->balance);
    }

    public function test_voiding_a_cash_invoice_leaves_the_customers_credit_balance_alone(): void
    {
        $this->actingAsRole('Administrator');
        $cash = $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'subtotal' => 100, 'tax_amount' => 0, 'total' => 100, 'balance' => 100]);
        $credit = $this->invoice(['subtotal' => 50, 'tax_amount' => 0, 'total' => 50, 'balance' => 50]);

        $this->postJson("/api/v1/invoices/{$cash->id}/void")->assertOk();
        $this->assertSame('600.00', $this->customer->fresh()->balance);

        $this->postJson("/api/v1/invoices/{$credit->id}/void")->assertOk();
        $this->assertSame('550.00', $this->customer->fresh()->balance);
    }

    public function test_an_imported_invoice_of_a_cash_customer_is_cash_never_overdue_and_adds_nothing_to_his_balance(): void
    {
        $this->actingAsRole('Administrator');
        Customer::factory()->recycle($this->tenant)->create(['name' => 'Cash Clinic', 'pay_terms' => 'Cash', 'balance' => 0]);
        $csv = "Customer,Issued Date,Due Date,Subtotal,Tax Amount,Paid\nCash Clinic,2026-01-10,2026-01-12,1000,0,0\n";

        $this->postJson('/api/v1/invoices/import', ['file' => UploadedFile::fake()->createWithContent('invoices.csv', $csv)])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $this->assertDatabaseHas('invoices', ['total' => '1000.00', 'payment_method_id' => $this->paymentMethodId($this->tenant), 'status' => 'outstanding']);
        $this->assertSame('0.00', Customer::query()->where('name', 'Cash Clinic')->value('balance'));
    }

    public function test_the_invoice_says_when_it_is_awaiting_collection(): void
    {
        $this->actingAsRole('Accountant');
        $open = $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 100]);
        $settled = $this->invoice(['payment_method_id' => $this->paymentMethodId($this->tenant), 'balance' => 0, 'paid' => 1000, 'status' => 'paid']);

        $this->getJson("/api/v1/invoices/{$open->id}")->assertOk()
            ->assertJsonPath('data.payment_method.name', 'Cash')
            ->assertJsonPath('data.awaiting_collection', true);
        $this->getJson("/api/v1/invoices/{$settled->id}")->assertOk()
            ->assertJsonPath('data.awaiting_collection', false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->recycle([$this->tenant, $this->customer])->create($attributes);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    private function orderWithStock(string $payType): SalesOrder
    {
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 20, 'tax_pct' => 14]);
        InventoryBatch::factory()->recycle([$this->tenant, $product, $warehouse])->withQtyCartons(100)->create();

        $order = SalesOrder::factory()->recycle([$this->tenant, $this->customer, $warehouse])->create([
            'sales_rep_id' => User::factory()->recycle($this->tenant)->create()->id,
            'payment_method_id' => $payType === 'cash' ? $this->paymentMethodId($this->tenant) : null,
            'status' => 'draft',
            'subtotal' => 650,
            'tax_amount' => 91,
            'total' => 741,
        ]);

        SalesOrderLine::factory()->for($order, 'salesOrder')->create([
            'product_id' => $product->id, 'qty' => 10, 'unit' => 'Carton', 'unit_price' => 65, 'free_qty' => 0, 'subtotal' => 650,
        ]);

        return $order;
    }
}
