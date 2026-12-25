<?php

namespace Modules\Core\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Expenses\Models\Expense;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\Supplier;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Delivery;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsWorkbooks;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class ProductionImportTest extends TestCase
{
    use BuildsWorkbooks, EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->admin = $this->userWithRole('Administrator');
    }

    public function test_loads_warehouses_suppliers_products_and_customers_from_their_sheets(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        $this->assertSame(['Branch Warehouse', 'Main Warehouse'], Warehouse::query()->orderBy('name')->pluck('name')->all());
        $this->assertDatabaseHas('warehouses', ['name' => 'Main Warehouse', 'city' => '', 'governorate' => '', 'status' => 'active']);

        $this->assertSame(['Interpharma', 'Vetcomed'], Supplier::query()->orderBy('name')->pluck('name')->all());

        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseHas('products', ['sku' => 'IP-1', 'name' => 'Equiyeast 3 kg', 'tax_pct' => '0.00', 'active' => 1]);
        // The sheet gives no carton size, so the product is packed in its pack unit alone.
        $equiyeast = Product::query()->where('sku', 'IP-1')->firstOrFail();
        $this->assertSame(['Pack'], $equiyeast->units->pluck('unit.name')->all());
        $this->assertSame(1, $equiyeast->carton_qty);
        // The sheet's cost is 109.27, but the product's cost follows the latest receipt: purchase order MO-3 brought it in at 90.
        $this->assertSame('90.00', Product::query()->where('sku', 'IP-1')->value('pack_cost_price'));
        $this->assertDatabaseHas('products', ['sku' => 'OT-1', 'name' => 'Delivery service', 'pack_cost_price' => '0.00']);
        $this->assertSame('Pack', Product::query()->where('sku', 'OT-1')->firstOrFail()->packUnit?->name);
        $this->assertSame('Supplement', Product::query()->where('sku', 'IP-1')->firstOrFail()->category()->value('name'));
        $this->assertSame(2, ProductCategory::query()->count());
    }

    public function test_fills_what_the_masters_leave_empty_from_the_sheets_that_know_it(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        // The empty category of a product is its nature; its factory is the one on its production orders.
        $this->assertSame('Service', Product::query()->where('sku', 'OT-1')->firstOrFail()->category()->value('name'));
        $this->assertSame('Interpharma', Product::query()->where('sku', 'IP-1')->firstOrFail()->supplier()->value('name'));
        $this->assertNull(Product::query()->where('sku', 'OT-1')->value('supplier_id'));

        // The empty category of a customer is its kind on the code map.
        $this->assertSame(['VP-1' => 'Clinic', 'EY-1' => 'Retailer', 'TG-1' => 'Other', 'TG-2' => 'Other'], Customer::query()->pluck('type', 'code')->all());
    }

    public function test_keeps_the_customer_code_so_two_customers_can_share_a_name(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        $this->assertDatabaseCount('customers', 4);
        $this->assertSame(2, Customer::query()->where('name', 'El Tobgy Co.')->count());
        $this->assertDatabaseHas('customers', ['code' => 'VP-1', 'name' => 'Ahmed Vet', 'pay_terms' => 'Credit', 'credit_days' => 45, 'status' => 'active', 'credit_limit' => null, 'phone' => null]);
        $this->assertDatabaseHas('customers', ['code' => 'EY-1', 'pay_terms' => 'Cash']);
        $this->assertDatabaseHas('customers', ['code' => 'TG-1', 'status' => 'inactive']);
    }

    public function test_production_orders_become_received_orders_with_their_goods_in_stock(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--only' => ['warehouses', 'suppliers', 'products', 'purchases']])
            ->expectsOutputToContain('the cost of MO-2 was typed as an odd number and read as 120.5')
            ->assertSuccessful();

        $this->assertDatabaseCount('purchase_orders', 3);
        $order = PurchaseOrder::query()->where('notes', 'Production order MO-2')->firstOrFail();
        $this->assertSame('received', $order->status);
        $this->assertTrue($order->stock_added);
        $this->assertSame(Warehouse::query()->where('name', 'Main Warehouse')->value('id'), $order->warehouse_id);
        $this->assertSame('2024-06-01', $order->received_date->toDateString());
        $this->assertSame('602.50', $order->total);
        $this->assertSame(Supplier::query()->where('name', 'Interpharma')->value('id'), $order->supplier_id);

        $batch = InventoryBatch::query()->where('batch_no', 'MO-2')->firstOrFail();
        $this->assertSame(5, $batch->qty_cartons);
        $this->assertSame('120.50', $batch->cost_per_carton);
        $this->assertSame($order->warehouse_id, $batch->warehouse_id);
        $this->assertSame('2024-06-01', $batch->rcv_date->toDateString());
        $this->assertSame('2026-06-01', $batch->exp_date->toDateString());
        $this->assertSame($order->id, $batch->source_po_id);

        $movement = StockMovement::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('purchase_receipt', $movement->type);
        $this->assertSame('2024-06-01', $movement->occurred_at->toDateString());

        // Stock comes in against Opening Balance Equity: nothing is owed to the supplier.
        $this->assertSame('1872.50', Account::query()->where('code', '1300')->firstOrFail()->balance);
        $this->assertSame('1872.50', Account::query()->where('code', '3300')->firstOrFail()->balance);
        $this->assertSame('0.00', Supplier::query()->where('name', 'Interpharma')->value('balance'));
    }

    public function test_a_missing_warehouse_is_made_when_the_orders_need_one(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--only' => ['suppliers', 'products', 'purchases']])->assertSuccessful();

        $this->assertSame(['Main Warehouse'], Warehouse::query()->pluck('name')->all());
        $this->assertSame(3, InventoryBatch::query()->where('warehouse_id', Warehouse::query()->value('id'))->count());
    }

    public function test_turns_the_invoice_lines_into_delivered_orders_with_invoices_and_deliveries(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        $this->assertDatabaseCount('sales_orders', 3);
        $this->assertDatabaseCount('deliveries', 3);
        $this->assertDatabaseCount('invoices', 3);

        $mainWarehouse = Warehouse::query()->where('name', 'Main Warehouse')->value('id');
        $invoice = Invoice::query()->where('number', 'SI-1')->firstOrFail();
        $order = SalesOrder::query()->findOrFail($invoice->so_id);

        $this->assertSame($mainWarehouse, $order->warehouse_id);
        $this->assertSame($this->admin->id, $order->sales_rep_id);
        $this->assertSame('delivered', $order->status);
        $this->assertTrue($order->stock_deducted);
        $this->assertNull($order->payment_method_id);
        $this->assertSame('2024-06-06', $order->order_date->toDateString());
        // Ahmed Vet pays in 45 days (the sheet's Credit Days), not the 30 a customer without terms gets.
        $this->assertSame('2024-07-21', $order->due_date->toDateString());
        $this->assertSame('645.00', $order->total);
        $this->assertSame(
            [['IP-1', 1, '285.00', '285.00'], ['OT-1', 2, '180.00', '360.00']],
            $order->lines()->with('product')->get()->sortBy('product.sku')->map(fn ($line) => [$line->product->sku, $line->qty, $line->unit_price, $line->subtotal])->values()->all(),
        );
        $this->assertSame([$mainWarehouse], $order->lines()->pluck('warehouse_id')->unique()->all());

        $delivery = Delivery::query()->where('so_id', $order->id)->firstOrFail();
        $this->assertSame($invoice->id, $delivery->invoice_id);
        $this->assertSame('delivered', $delivery->status);
        $this->assertSame('2024-06-06', $delivery->delivery_date->toDateString());

        $cashOrder = SalesOrder::query()->where('customer_id', Customer::query()->where('code', 'TG-2')->value('id'))->firstOrFail();
        $this->assertSame('Cash', $cashOrder->paymentMethod->name);
        $this->assertSame('2024-06-12', $cashOrder->due_date->toDateString());
        $this->assertSame('10.00', $cashOrder->lines()->firstOrFail()->discount_pct);
        $this->assertSame('360.00', $cashOrder->total);
    }

    public function test_a_document_of_free_goods_is_recorded_as_a_paid_invoice_of_zero_that_still_takes_the_stock(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        $invoice = Invoice::query()->where('number', 'SI-2')->firstOrFail();
        $this->assertSame('0.00', $invoice->total);
        $this->assertSame('0.00', $invoice->balance);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('2024-06-09', $invoice->issued_date->toDateString());

        $order = SalesOrder::query()->findOrFail($invoice->so_id);
        $this->assertSame('delivered', $order->status);
        $this->assertSame('0.00', $order->total);
        $this->assertSame(Customer::query()->where('code', 'EY-1')->value('id'), $order->customer_id);
        $this->assertSame(Warehouse::query()->where('name', 'Main Warehouse')->value('id'), $order->warehouse_id);

        $line = $order->lines()->firstOrFail();
        $this->assertSame(3, $line->qty);
        $this->assertSame('250.00', $line->unit_price);
        $this->assertSame('100.00', $line->discount_pct);
        $this->assertSame('0.00', $line->subtotal);
        $this->assertDatabaseHas('deliveries', ['so_id' => $order->id, 'invoice_id' => $invoice->id, 'status' => 'delivered']);

        // Nothing is owed and no revenue is made, but the 3 packs left the shelf at what they cost.
        $this->assertSame('0.00', Customer::query()->where('code', 'EY-1')->firstOrFail()->balance);
        $this->assertSame(3, StockMovement::query()->where('reference_id', $order->id)->where('type', 'sale')->sum('qty_cartons') * -1);
        $this->assertSame(0, DB::table('journal_entries')->where('ref', $invoice->id)->count());
    }

    public function test_the_sold_stock_leaves_the_oldest_batches_and_returns_go_back_in(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])
            ->expectsOutputToContain('OT-1 Delivery service: 2 unit(s) in 1 sale line(s) were sold with no stock behind them')
            ->assertSuccessful();

        // 18 delivered, 8 sold (1 + 3 given free + 4, from the oldest batch), 2 returned into the latest one.
        $this->assertSame(['MO-1' => 2, 'MO-2' => 5, 'MO-3' => 5], InventoryBatch::query()->orderBy('batch_no')->pluck('qty_cartons', 'batch_no')->all());
        $this->assertSame(3, StockMovement::query()->where('type', 'sale')->count());
        $this->assertSame('2024-06-12', StockMovement::query()->where('type', 'sale')->orderByDesc('occurred_at')->firstOrFail()->occurred_at->toDateString());

        $return = StockMovement::query()->where('type', 'sale_return')->firstOrFail();
        $this->assertSame(2, $return->qty_cartons);
        $this->assertSame('MO-3', $return->batch_no);

        // The goods that left cost 800 (8 × 100, free ones included); the 2 back in are worth 180 (2 × 90).
        $this->assertSame('1252.50', Account::query()->where('code', '1300')->firstOrFail()->balance);
        $this->assertSame('620.00', Account::query()->where('code', '5100')->firstOrFail()->balance);
    }

    public function test_turns_the_return_documents_into_restocked_credits_on_the_customers_open_invoices(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--only' => ['warehouses', 'suppliers', 'products', 'customers', 'purchases', 'invoices']])
            ->assertSuccessful();

        $this->assertDatabaseCount('returns', 1);
        $return = ReturnRecord::query()->firstOrFail();
        $this->assertSame('Sales Return', $return->type);
        $this->assertSame('300.00', $return->amount);
        $this->assertSame(2, $return->qty);
        $this->assertSame('2024-06-20', $return->return_date->toDateString());
        $this->assertTrue($return->restocked);
        $this->assertSame('MO-3', $return->batch_no);
        $this->assertSame(Product::query()->where('sku', 'IP-1')->value('id'), $return->product_id);

        $invoice = Invoice::query()->where('number', 'SI-1')->firstOrFail();
        $this->assertSame($invoice->id, $return->invoice_id);
        $this->assertSame('300.00', $invoice->returned_total);
        $this->assertSame('345.00', $invoice->balance);
        $this->assertSame('345.00', Customer::query()->where('code', 'VP-1')->firstOrFail()->balance);
    }

    public function test_collections_settle_the_invoices_they_name_on_the_day_they_were_paid(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        $this->assertDatabaseCount('collections', 3);

        $paid = Invoice::query()->where('number', 'SI-1')->firstOrFail();
        $this->assertSame('paid', $paid->status);
        $this->assertSame('345.00', $paid->paid);
        $this->assertSame('0.00', $paid->balance);

        $collection = Collection::query()->where('reference', 'CL-1')->firstOrFail();
        $this->assertSame($paid->id, $collection->invoice_id);
        $this->assertSame('Bank Transfer', $collection->paymentMethod->name);
        $this->assertSame('345.00', $collection->amount);
        $this->assertSame('2024-06-10', $collection->payment_date->toDateString());
        $this->assertSame($this->admin->id, $collection->collected_by);
        $this->assertSame('0.00', Customer::query()->where('code', 'VP-1')->firstOrFail()->balance);

        // Two partial payments on the cash customer's invoice: 100 cash, and 60 given in goods.
        $partial = Invoice::query()->where('number', 'SI-3')->firstOrFail();
        $this->assertSame('partial', $partial->status);
        $this->assertSame('160.00', $partial->paid);
        $this->assertSame('200.00', $partial->balance);
        $this->assertSame('Cash', Collection::query()->where('reference', 'CL-2')->first()->paymentMethod->name);
        $this->assertNull(Collection::query()->where('reference', 'CL-4')->value('payment_method_id'));
        $this->assertSame('بدون قيمه', Collection::query()->where('reference', 'CL-4')->value('notes'));
    }

    public function test_a_payment_in_goods_comes_off_sales_revenue_not_cash_and_a_return_is_not_paid_twice(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])
            ->expectsOutputToContain('CL-3 (Ahmed Vet): 50 is a return, already credited by its return document')
            ->assertSuccessful();

        $this->assertDatabaseMissing('collections', ['reference' => 'CL-3']);

        // Receivable: 645 + 360 billed, 300 returned, 345 + 100 + 60 settled.
        $this->assertSame('200.00', Account::query()->where('code', '1200')->firstOrFail()->balance);
        // Cash: the 100 that settled SI-3 and the 500 that settled nothing and became customer credit.
        $this->assertSame('600.00', Account::query()->where('code', '1110')->firstOrFail()->balance);
        // Revenue: 645 + 360 billed, less the 300 return and the 60 given in goods.
        $this->assertSame('645.00', Account::query()->where('code', '4100')->firstOrFail()->balance);
        $this->assertSame(
            round((float) DB::table('journal_lines')->sum('debit'), 2),
            round((float) DB::table('journal_lines')->sum('credit'), 2),
        );
    }

    public function test_a_payment_beyond_what_the_customer_owes_is_booked_as_customer_credit(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])
            ->expectsOutputToContain('CL-5 (Ahmed Vet, 2024-06-19): 500 of 500 was more than the customer owed; booked as customer credit.')
            ->assertSuccessful();

        $credit = CustomerCredit::query()->firstOrFail();
        $ahmed = Customer::query()->where('code', 'VP-1')->firstOrFail();
        $this->assertSame($ahmed->id, $credit->customer_id);
        $this->assertSame('500.00', $credit->amount);
        $this->assertSame('Cash', $credit->paymentMethod->name);
        $this->assertSame('CL-5', $credit->reference);
        $this->assertSame('2024-06-19', $credit->payment_date->toDateString());
        $this->assertSame($this->admin->id, $credit->collected_by);
        $this->assertSame('500.00', $ahmed->credit_balance);

        // It is money received (Dr Cash) that the company owes back until it is used (Cr Customer Credits).
        $this->assertSame('500.00', Account::query()->where('code', '2500')->firstOrFail()->balance);
        $entry = JournalLine::query()->where('account_code', '2500')->firstOrFail()->journalEntry;
        $this->assertSame('2024-06-19', $entry->entry_date->toDateString());
        $this->assertSame(['1110' => '500.00'], $entry->lines->where('debit', '>', 0)->pluck('debit', 'account_code')->all());
    }

    public function test_a_settlement_given_instead_of_money_is_never_booked_as_customer_credit(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])
            ->expectsOutputToContain('CL-6 (Ahmed Vet, 2024-06-21): 70 of 70 given instead of money is more than the customer owed; that part was not imported.')
            ->assertSuccessful();

        $this->assertDatabaseMissing('customer_credits', ['reference' => 'CL-6']);
        $this->assertDatabaseMissing('collections', ['reference' => 'CL-6']);
        $this->assertSame('500.00', Customer::query()->where('code', 'VP-1')->firstOrFail()->credit_balance);
    }

    public function test_the_expense_lists_are_booked_once_each_with_a_category_and_a_date(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        // Posters appears on both lists: taken once.
        $this->assertDatabaseCount('expenses', 4);
        $this->assertSame(['approved'], Expense::query()->pluck('status')->unique()->all());
        $this->assertSame(['Bank Transfer'], Expense::query()->with('paymentMethod')->get()->pluck('paymentMethod.name')->unique()->all());
        $this->assertSame(0, Expense::query()->whereNull('journal_entry_id')->count());

        $posters = Expense::query()->where('description', 'Posters')->firstOrFail();
        $this->assertSame('2025-08-01', $posters->expense_date->toDateString());
        $this->assertSame('Marketing', $posters->category->name);
        $this->assertSame('2025-09-01', Expense::query()->where('description', 'like', 'Plan Design%')->firstOrFail()->expense_date->toDateString());

        // The list without dates starts on the month of the first invoice.
        $salaries = Expense::query()->where('description', 'مرتبات')->firstOrFail();
        $this->assertSame('2024-06-01', $salaries->expense_date->toDateString());
        $this->assertSame('Salaries & Wages', $salaries->category->name);
        $this->assertSame('Rent', Expense::query()->where('description', 'مصاريف ايجار مخازن')->firstOrFail()->category->name);
        $this->assertSame('145000.00', Account::query()->where('code', '6200')->firstOrFail()->balance);
    }

    public function test_a_company_with_no_chart_of_accounts_gets_the_standard_one_and_keeps_its_own_accounts(): void
    {
        PaymentMethod::query()->delete();
        Account::query()->delete();
        $custom = Account::factory()->recycle($this->tenant)->create(['code' => '1300', 'name' => 'My own inventory account', 'type' => 'Asset']);

        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets())])->assertSuccessful();

        $this->assertDatabaseHas('chart_of_accounts', ['tenant_id' => $this->tenant->id, 'code' => '4100', 'name' => 'Sales Revenue']);
        $this->assertDatabaseHas('chart_of_accounts', ['tenant_id' => $this->tenant->id, 'code' => '2500', 'name' => 'Customer Credits']);
        $this->assertDatabaseHas('payment_methods', ['tenant_id' => $this->tenant->id, 'name' => 'Cash']);
        $this->assertSame('My own inventory account', $custom->fresh()->name);
        $this->assertSame(1, Account::query()->where('code', '1300')->count());
        $this->assertSame('1252.50', Account::query()->where('code', '1300')->firstOrFail()->balance);
    }

    public function test_importing_the_same_workbook_again_adds_nothing(): void
    {
        $file = $this->writeWorkbook($this->sheets());
        $this->artisan('production:import', ['file' => $file])->assertSuccessful();
        $before = $this->snapshot();

        $this->artisan('production:import', ['file' => $file])->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_dry_run_checks_everything_and_saves_nothing(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--dry-run' => true])
            ->expectsOutputToContain('Nothing was saved')
            ->assertSuccessful();

        foreach (['warehouses', 'suppliers', 'products', 'customers', 'purchase_orders', 'inventory_batches', 'stock_movements', 'sales_orders', 'deliveries', 'invoices', 'returns', 'collections', 'customer_credits', 'expenses', 'journal_entries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame('0.00', Account::query()->where('code', '1200')->firstOrFail()->balance);
    }

    public function test_one_bad_row_saves_nothing_from_any_sheet_and_names_the_row(): void
    {
        $sheets = $this->sheets();
        $sheets['Invoice Data 2024, 25, 26'][] = ['SI-9', 45470, 'ZZ-9', 'Nobody', 'IP-1', 'Equiyeast 3 kg', 1, 100, 0];

        $this->artisan('production:import', ['file' => $this->writeWorkbook($sheets)])
            ->expectsOutputToContain('Nothing was imported. The invoices and returns sheet has 1 row(s) to fix')
            ->expectsOutputToContain('Row 8 (customer_code): No customer with code "ZZ-9".')
            ->assertFailed();

        $this->assertDatabaseCount('warehouses', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_returns_for_a_product_that_was_not_imported_are_rejected(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--only' => ['customers', 'invoices']])
            ->expectsOutputToContain('No product with code "IP-1". Import the products first.')
            ->assertFailed();

        $this->assertDatabaseCount('customers', 0);
    }

    public function test_the_only_option_imports_just_those_sheets(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--only' => ['customers']])->assertSuccessful();

        $this->assertDatabaseCount('customers', 4);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_rejects_an_unknown_only_value_and_an_unreadable_file(): void
    {
        $this->artisan('production:import', ['file' => $this->writeWorkbook($this->sheets()), '--only' => ['customers', 'payroll']])
            ->expectsOutputToContain('Unknown --only value(s): payroll')
            ->assertFailed();

        $this->artisan('production:import', ['file' => '/no/such/workbook.xlsx'])
            ->expectsOutputToContain('Cannot read the file')
            ->assertFailed();
    }

    public function test_needs_one_account_or_the_one_named_with_the_user_option(): void
    {
        $file = $this->writeWorkbook($this->sheets());
        $second = $this->userWithRole('Accountant');

        $this->artisan('production:import', ['file' => $file])
            ->expectsOutputToContain('more than one account')
            ->assertFailed();

        $this->artisan('production:import', ['file' => $file, '--user' => $second->email, '--only' => ['customers']])->assertSuccessful();
        $this->artisan('production:import', ['file' => $file, '--user' => 'nobody@example.com'])
            ->expectsOutputToContain('No account with the email nobody@example.com')
            ->assertFailed();

        User::query()->delete();
        $this->artisan('production:import', ['file' => $file])
            ->expectsOutputToContain('Run production:reset first')
            ->assertFailed();
    }

    /**
     * The company's workbook in miniature: its sheets in its own order and layout, "NEEDED" cells, a title above
     * the warehouse headings, trailing spaces in names, formula-only filler rows, a doubled point in a cost.
     * Ahmed Vet is billed 645 (SI-1) and returns 300 (RT-1) and pays 345; the cash customer El Tobgy is billed 360 (SI-3).
     *
     * @return array<string, list<list<mixed>>>
     */
    private function sheets(): array
    {
        $line = '=IF(A2="","",G2*H2*(1-I2))';
        $lookup = '=IF(1=1,"","")';

        return [
            'Marketing Expansions ' => [
                ['Date ', 'Item ', 'Cost  '],
                ['Aug.2025', 'Posters', 500],
                ['sep.2025', 'Plan Design “Asmaa”', 1500],
            ],
            'Company aset' => [
                ['Date ', 'Item ', 'Cost  ', '2027'],
                [null, 'مرتبات ', 118000, null],
                [null, 'مصاريف ايجار مخازن', 25000, null],
                ['Aug.2025', 'Posters', 500, null],
            ],
            'Customer Master Sheet' => [
                ['Customer Code', 'acc.name', 'Customer Type', 'Customer Category', 'Governorate', 'City', 'Phone', 'Credit Limit', 'Currency', 'Active Status', 'Credit Days'],
                ['VP-1', 'Ahmed Vet', 'Account / collection customer', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'EGP', 'Active', 45],
                ['EY-1', 'Alfarida Stud', 'Cash customer', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'EGP', 'Active'],
                ['TG-1', 'El Tobgy Co.', 'Account / collection customer', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'EGP', 'Collection-only'],
                ['TG-2', 'El Tobgy Co.', 'Cash customer', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'NEEDED', 'EGP', 'Active'],
            ],
            'Product Master Sheet ' => [
                ['Product Code', 'Product Name Arabic', 'Product Name English', 'Product Nature ', 'Category', 'Packaging', 'Tax Category', 'Standard Cost', 'Sales price  ', 'Active Status'],
                ['IP-1', 'أكوين', 'Equiyeast 3 kg', 'Powder', 'Supplement ', 'Pack ', 'Non Taxable ', 109.27, null, 'Active'],
                ['OT-1', 'NEEDED', 'Delivery service', 'Service ', 'NEEDED', 'NEEDED', 'Non Taxable ', 'NEEDED', null, 'Active'],
            ],
            'Warehouse Master' => [
                ['سجل المخازن (Warehouse Master)'],
                [],
                ['كود المخزن', 'Warehouse Name', 'اسم المخزن', 'نوع المخزن', null, 'النمط'],
                ['WM-1', 'Main Warehouse', 'المخزن الرئيسي', 'Main', null, 'WM-240601'],
                ['BW-1', 'Branch Warehouse', 'المخزن الفرعي', 'Branch', null, 'meaning of the codes'],
            ],
            'Invoice Data 2024, 25, 26' => [
                ['Invoice Number', 'Date', 'Customer Code ', 'Customer Name', 'Product Code', 'Product', 'Units', 'Price', 'Discount %', 'Line Total'],
                ['SI-1', 45449, 'VP-1', 'Ahmed Vet', 'IP-1', 'Equiyeast 3 kg', 1, 285, 0, $line],
                ['SI-1', 45449, 'VP-1', 'Ahmed Vet', 'OT-1', 'Delivery service', 2, 180, 0, $line],
                ['SI-2', 45452, 'EY-1', 'Alfarida Stud', 'IP-1', 'Equiyeast 3 kg', 3, 250, 1, $line],
                ['SI-3', 45455, 'TG-2', 'El Tobgy Co.', 'IP-1', 'Equiyeast 3 kg', 4, 100, 0.1, $line],
                ['RT-1', 45463, 'VP-1', 'Ahmed Vet', 'IP-1', 'Equiyeast 3 kg', 2, -150, 0, $line],
                [null, null, null, null, null, null, null, null, null, $line],
            ],
            'Collection cycle 24,25,26' => [
                ['التاريخ', 'كود العميل', 'اسم العميل', 'نوع العميل ', 'رقم إيصال', 'حساب التوريد', 'المحصل', 'المتبقي', 'بيان', 'الفواتير المحصلة', 'ملاحظات تصحيح'],
                [45450, $lookup, 'Ahmed Vet', 'آجل ', null, 645, null, $lookup, null, null, null],
                [45453, $lookup, 'Ahmed Vet', 'آجل ', 'CL-1', null, 345, $lookup, 'insta', 'SI-1', null],
                [45457, $lookup, 'El Tobgy Co.', 'نقدي', 'CL-2', null, 100, $lookup, 'cash', null, null],
                [45458, $lookup, 'Ahmed Vet', 'آجل ', 'CL-3', null, 50, $lookup, 'مرتجع', null, null],
                [45459, $lookup, 'El Tobgy Co.', 'نقدي', 'CL-4', null, 60, $lookup, 'بدون قيمه', null, null],
                [45462, $lookup, 'Ahmed Vet', 'آجل ', 'CL-5', null, 500, $lookup, 'cash', null, null],
                [45464, $lookup, 'Ahmed Vet', 'آجل ', 'CL-6', null, 70, $lookup, 'بدون قيمه', null, null],
                [null, $lookup, null, null, null, null, null, $lookup, null, null, null],
            ],
            'Production 24, 25, 26' => [
                ['Po. Numer   ', 'supplier or manufacturer', 'Product Code', 'Product ', 'Cost Per Unit ', 'Total Quantity ', 'Total Cost', 'Delivery date'],
                ['MO-1', 'Interpharma', 'IP-1', 'Equiyeast 3 kg', 100, 10, '=F2*E2', 45440],
                ['MO-2', 'Interpharma', 'IP-1', 'Equiyeast 3 kg', '120..5', 5, '=F3*E3', 45444],
                ['MO-3', 'Vetcomed', 'IP-1', 'Equiyeast 3 kg', 90, 3, '=F4*E4', 45445],
                [null, null, null, null, null, null, '=F5*E5', null],
            ],
            'Code Map' => [
                ['خريطة الأكواد: القديم -> الجديد'],
                [],
                ['كود العميل القديم', 'كود العميل الجديد', 'اسم العميل (acc.name)', 'التصنيف', 'نوع العميل'],
                ['CUS-1', 'VP-1', 'Ahmed Vet', 'Doctor', 'Account / collection customer'],
                ['CUS-2', 'EY-1', 'Alfarida Stud', 'Vet pharmacy', 'Cash customer'],
                ['CUS-3', 'TG-1', 'El Tobgy Co.', 'Other (random letters)', 'Account / collection customer'],
                ['CUS-4', 'TG-2', 'El Tobgy Co.', 'Captain / equestrian', 'Cash customer'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'orders' => SalesOrder::query()->count(),
            'invoices' => Invoice::query()->count(),
            'returns' => ReturnRecord::query()->count(),
            'collections' => Collection::query()->count(),
            'customer credits' => CustomerCredit::query()->count(),
            'customer credit balances' => Customer::query()->sum('credit_balance'),
            'expenses' => Expense::query()->count(),
            'purchase orders' => PurchaseOrder::query()->count(),
            'batches' => InventoryBatch::query()->sum('qty_cartons'),
            'movements' => StockMovement::query()->count(),
            'customers' => Customer::query()->count(),
            'products' => Product::query()->count(),
            'journal entries' => DB::table('journal_entries')->count(),
            'receivable' => Account::query()->where('code', '1200')->value('balance'),
            'customer balances' => Customer::query()->sum('balance'),
        ];
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);

        return $user;
    }
}
