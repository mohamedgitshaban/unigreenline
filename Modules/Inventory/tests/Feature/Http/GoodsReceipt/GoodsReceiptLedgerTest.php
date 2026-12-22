<?php

namespace Modules\Inventory\Tests\Feature\Http\GoodsReceipt;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\Concerns\ReadsJournal;
use Tests\TestCase;

class GoodsReceiptLedgerTest extends TestCase
{
    use EnsuresLedgerAccounts, ReadsJournal, RefreshDatabase;

    public function test_a_manual_receipt_puts_its_value_into_inventory_against_opening_balance_equity(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($tenant);
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
        $product = Product::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $this->postJson('/api/v1/inventory/grn', [
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'batch_no' => 'OPEN-1',
            'qty_cartons' => 5, 'cost_per_carton' => 120, 'exp_date' => now()->addYear()->toDateString(),
        ])->assertCreated();

        $this->assertSame('600.00', Account::query()->where('tenant_id', $tenant->id)->where('code', '1300')->first()->balance);
        $this->assertSame('600.00', Account::query()->where('tenant_id', $tenant->id)->where('code', '3300')->first()->balance);
    }

    public function test_a_manual_receipt_entry_names_the_batch_and_returns_it_in_full(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($tenant);
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
        $product = Product::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $batchId = $this->postJson('/api/v1/inventory/grn', [
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'batch_no' => 'OPEN-1',
            'qty_cartons' => 5, 'cost_per_carton' => 120, 'exp_date' => now()->addYear()->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('journal_entries', [
            'ref' => $batchId, 'ref_type' => 'stock_batch', 'description' => 'Manual goods receipt, batch OPEN-1',
            'description_key' => 'accounting.journal.goods_receipt_manual',
        ]);
        $entry = $this->journalEntriesOf($tenant, $batchId, 'ar')->sole();
        $this->assertSame('استلام بضاعة يدوي، الدفعة OPEN-1', $entry['description']);
        $this->assertSame($batchId, $entry['reference']['document']['id']);
    }
}
