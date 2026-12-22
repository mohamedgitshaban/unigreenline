<?php

namespace Modules\Sales\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\JournalEntry;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\SalesOrder;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * Sales entries written before references were typed named their documents by id; the backfill finds the
 * document, sets the type, and words the entry again with the document numbers.
 */
class BackfillSalesJournalReferencesTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    public function test_legacy_sales_entries_are_typed_and_reworded_with_document_numbers_instead_of_ids(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $customer = Customer::factory()->recycle($tenant)->create(['credit_limit' => 100000, 'balance' => 0]);
        $product = Product::factory()->recycle($tenant)->create(['tax_pct' => 10]);
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons(10)->create(['cost_per_carton' => 50]);
        $this->ensureLedgerAccounts($tenant);
        $administrator = User::factory()->recycle($tenant)->create();
        $administrator->assignRole('Administrator');
        Sanctum::actingAs($administrator);

        $orderId = $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $customer->id, 'order_date' => '2026-12-15', 'payment_method_id' => null,
            'lines' => [['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 4, 'unit' => 'Carton', 'unit_price' => 100]],
        ])->assertCreated()->json('data.id');
        $invoice = Invoice::query()->where('so_id', $orderId)->firstOrFail();
        $collectionId = $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 100])->assertCreated()->json('data.id');
        $order = SalesOrder::query()->findOrFail($orderId);
        $collection = Collection::query()->findOrFail($collectionId);

        $legacy = [
            $orderId => "Cost of goods sold for sales order {$orderId}",
            $invoice->id => "Invoice for sales order {$orderId}",
            $collectionId => "Collection for invoice {$invoice->id}",
        ];
        foreach ($legacy as $ref => $text) {
            DB::table('journal_entries')->where('ref', $ref)->update(['ref_type' => null, 'description_key' => null, 'description_params' => null, 'description' => $text]);
        }

        $this->artisan('accounting:backfill-journal-references')->expectsOutputToContain('Updated 3 of 3')->assertSuccessful();

        $this->assertEntry($orderId, 'sales_order', 'accounting.journal.cost_of_goods_sold', "Cost of goods sold for sales order {$order->number}");
        $this->assertEntry($invoice->id, 'invoice', 'accounting.journal.invoice_issued', "Invoice {$invoice->number} for sales order {$order->number}");
        $this->assertEntry($collectionId, 'collection', 'accounting.journal.collection_received', "Collection {$collection->number} for invoice {$invoice->number}");
    }

    private function assertEntry(string $ref, string $type, string $key, string $english): void
    {
        $this->assertDatabaseHas('journal_entries', ['ref' => $ref, 'ref_type' => $type, 'description_key' => $key, 'description' => $english]);
        $this->assertSame(1, JournalEntry::query()->where('ref', $ref)->count());
    }
}
