<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Services\RecordCustomerCreditService;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * The entries a sale posts name their documents by number (never by id), read in the language asked for,
 * and each carries the document it came from.
 */
class SalesJournalReferencesTest extends TestCase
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
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['name' => 'Nile Clinic', 'credit_limit' => 100000, 'balance' => 0]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 10]);
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(10)->create(['cost_per_carton' => 50]);
        $this->ensureLedgerAccounts($this->tenant);

        $admin = User::factory()->recycle($this->tenant)->create();
        $admin->assignRole('Administrator');
        Sanctum::actingAs($admin);
    }

    public function test_a_sale_posts_its_invoice_and_cost_entries_naming_the_documents_by_number(): void
    {
        $order = $this->sell();
        $invoice = Invoice::query()->where('so_id', $order['id'])->firstOrFail();

        $this->assertSame('SO-000001', $order['number']);
        $this->assertSame('INV-000001', $invoice->number);
        $this->assertDatabaseHas('journal_entries', [
            'ref' => $invoice->id, 'ref_type' => 'invoice', 'description' => 'Invoice INV-000001 for sales order SO-000001',
            'description_key' => 'accounting.journal.invoice_issued',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'ref' => $order['id'], 'ref_type' => 'sales_order', 'description' => 'Cost of goods sold for sales order SO-000001',
            'description_key' => 'accounting.journal.cost_of_goods_sold',
        ]);
    }

    public function test_the_ledger_reads_a_sales_entry_in_arabic_and_returns_its_invoice_in_full(): void
    {
        $order = $this->sell();
        $invoice = Invoice::query()->where('so_id', $order['id'])->firstOrFail();

        $entry = $this->entryNamed('الفاتورة INV-000001 لأمر البيع SO-000001', 'ar');

        $this->assertSame('invoice', $entry['reference']['type']);
        $this->assertSame('فاتورة', $entry['reference']['type_label']);
        $this->assertSame('INV-000001', $entry['reference']['number']);
        $this->assertSame($invoice->id, $entry['reference']['document']['id']);
        $this->assertSame('440.00', $entry['reference']['document']['total']);
    }

    public function test_a_collection_entry_names_the_collection_and_its_invoice(): void
    {
        $order = $this->sell();
        $invoiceId = Invoice::query()->where('so_id', $order['id'])->value('id');

        $collectionId = $this->postJson("/api/v1/invoices/{$invoiceId}/collect", ['amount' => 100])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('journal_entries', [
            'ref' => $collectionId, 'ref_type' => 'collection', 'description' => 'Collection COL-000001 for invoice INV-000001',
            'description_key' => 'accounting.journal.collection_received',
        ]);
        $this->assertSame($collectionId, $this->entryNamed('Collection COL-000001 for invoice INV-000001')['reference']['document']['id']);
    }

    public function test_cancelling_a_delivery_posts_a_cost_reversal_and_a_void_naming_the_documents(): void
    {
        $order = $this->sell();
        $invoiceId = Invoice::query()->where('so_id', $order['id'])->value('id');
        $deliveryId = $order['delivery']['id'];

        $this->postJson("/api/v1/deliveries/{$deliveryId}/cancel", ['reason' => 'Refused'])->assertOk();

        $this->assertDatabaseHas('journal_entries', [
            'ref' => $order['id'], 'ref_type' => 'sales_order', 'description' => 'Cancelled delivery: reversal of cost of goods sold for sales order SO-000001',
            'description_key' => 'accounting.journal.cost_of_goods_sold_cancelled',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'ref' => $invoiceId, 'ref_type' => 'invoice', 'description' => 'Void of invoice INV-000001', 'description_key' => 'accounting.journal.invoice_voided',
        ]);
    }

    public function test_a_return_entry_names_the_return(): void
    {
        $order = $this->sell();
        $invoiceId = Invoice::query()->where('so_id', $order['id'])->value('id');
        $lineId = $this->getJson("/api/v1/invoices/{$invoiceId}/lines")->json('data.0.id');

        $returnId = $this->postJson("/api/v1/invoices/{$invoiceId}/returns", ['type' => 'Sales Return', 'restocked' => true, 'lines' => [['line_id' => $lineId, 'qty' => 1]]])
            ->assertCreated()->json('data.0.id');

        $this->assertDatabaseHas('journal_entries', [
            'ref' => $returnId, 'ref_type' => 'return', 'description' => 'Sales return RET-000001', 'description_key' => 'accounting.journal.sales_return',
        ]);
        $this->assertSame($returnId, $this->entryNamed('Sales return RET-000001')['reference']['document']['id']);
    }

    public function test_a_customer_credit_entry_names_the_customer(): void
    {
        $credit = app(RecordCustomerCreditService::class)->record($this->customer, ['amount' => 75, 'payment_date' => '2026-12-01']);

        $this->assertDatabaseHas('journal_entries', [
            'ref' => $credit->id, 'ref_type' => 'customer_credit', 'description' => 'Customer credit from Nile Clinic',
            'description_key' => 'accounting.journal.customer_credit_received',
        ]);
        $this->assertSame($credit->id, $this->entryNamed('Customer credit from Nile Clinic')['reference']['document']['id']);
    }

    /**
     * A credit sale of 4 cartons at 100 plus 10% VAT, delivered at once.
     *
     * @return array<string, mixed>
     */
    private function sell(): array
    {
        return $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => null,
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 4, 'unit' => 'Carton', 'unit_price' => 100]],
        ])->assertCreated()->json('data');
    }

    /**
     * The ledger's entry with this description, as the API returns it.
     *
     * @return array<string, mixed>
     */
    private function entryNamed(string $description, string $locale = 'en'): array
    {
        $entries = $this->withHeaders(['Accept-Language' => $locale])->getJson('/api/v1/journal-entries?per_page=100')->assertOk()->json('data');
        $entry = collect($entries)->firstWhere('description', $description);

        $this->assertNotNull($entry, "No journal entry described as \"{$description}\" in: ".collect($entries)->pluck('description')->implode(' | '));

        return $entry;
    }
}
