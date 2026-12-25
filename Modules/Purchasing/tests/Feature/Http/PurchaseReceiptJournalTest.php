<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;
use Modules\Purchasing\Models\Supplier;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * What receiving an order books, kept as it is: stock at cost, the VAT paid on it apart from the stock, and what is
 * owed to the supplier for both.
 */
class PurchaseReceiptJournalTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    public function test_receiving_10_cartons_at_480_with_14_percent_vat_books_stock_input_vat_and_the_payable(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-23 10:00:00');
        $tenant = Tenant::factory()->create();
        $supplier = Supplier::factory()->recycle($tenant)->create(['balance' => 0]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $product = Product::factory()->recycle($tenant)->create(['tax_pct' => 14]);
        $po = PurchaseOrder::factory()->recycle([$tenant, $supplier, $warehouse])->create(['subtotal' => 4800, 'tax_amount' => 672, 'total' => 5472]);
        $line = PurchaseOrderLine::factory()->for($po, 'purchaseOrder')->create(['product_id' => $product->id, 'qty_cartons' => 10, 'cost_per_carton' => 480, 'total' => 4800]);
        $this->ensureLedgerAccounts($tenant);
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", ['receipts' => [['line_id' => $line->id, 'batch_no' => 'B-1', 'exp_date' => '2027-12-31']]])->assertOk();

        $entryId = DB::table('journal_entries')->where('tenant_id', $tenant->id)->where('ref', $po->id)->value('id');
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entryId, 'account_code' => '1300', 'debit' => '4800.00']);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entryId, 'account_code' => '1400', 'debit' => '672.00']);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entryId, 'account_code' => '2100', 'credit' => '5472.00']);
        $this->assertSame('-5472.00', $supplier->fresh()->balance);
    }
}
