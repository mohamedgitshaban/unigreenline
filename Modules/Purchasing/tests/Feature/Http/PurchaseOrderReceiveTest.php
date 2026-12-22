<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;
use Modules\Purchasing\Models\Supplier;
use Tests\Concerns\ReadsJournal;
use Tests\TestCase;

class PurchaseOrderReceiveTest extends TestCase
{
    use ReadsJournal, RefreshDatabase;

    public function test_purchasing_role_receives_the_order_and_adds_stock(): void
    {
        [$tenant, $po, $line, $product, $warehouse] = $this->arrange();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);
        Account::factory()->recycle($tenant)->create(['code' => '1300', 'type' => 'Asset']);
        Account::factory()->recycle($tenant)->create(['code' => '2100', 'type' => 'Liability']);

        $response = $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'receipts' => [
                ['line_id' => $line->id, 'batch_no' => 'BATCH-001', 'exp_date' => '2027-12-31'],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.status', 'received');
        $this->assertDatabaseHas('inventory_batches', ['batch_no' => 'BATCH-001', 'product_id' => $product->id]);
    }

    public function test_receiving_posts_an_entry_naming_the_purchase_order_by_number_and_returning_it_in_full(): void
    {
        [$tenant, $po, $line] = $this->arrange();
        $po->update(['po_number' => 'PO-0007']);
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);
        Account::factory()->recycle($tenant)->create(['code' => '1300', 'type' => 'Asset']);
        Account::factory()->recycle($tenant)->create(['code' => '2100', 'type' => 'Liability']);

        $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'receipts' => [['line_id' => $line->id, 'batch_no' => 'BATCH-001', 'exp_date' => '2027-12-31']],
        ])->assertOk();

        $this->assertDatabaseHas('journal_entries', [
            'ref' => $po->id, 'ref_type' => 'purchase_order', 'description' => 'Goods receipt for purchase order PO-0007',
            'description_key' => 'accounting.journal.goods_receipt',
        ]);
        $entry = $this->journalEntriesOf($tenant, $po->id, 'ar')->sole();
        $this->assertSame('استلام بضاعة لأمر الشراء PO-0007', $entry['description']);
        $this->assertSame('PO-0007', $entry['reference']['number']);
        $this->assertSame($po->id, $entry['reference']['document']['id']);
    }

    public function test_receiving_records_the_supplier_invoice_and_its_file(): void
    {
        Storage::fake();
        [$tenant, $po, $line] = $this->arrange();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);
        Account::factory()->recycle($tenant)->create(['code' => '1300', 'type' => 'Asset']);
        Account::factory()->recycle($tenant)->create(['code' => '2100', 'type' => 'Liability']);

        $filePath = $this->postJson('/api/v1/purchase-orders/invoices', [
            'invoice' => UploadedFile::fake()->create('inv.pdf', 50, 'application/pdf'),
        ])->assertCreated()->json('data.file_path');

        $response = $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'invoice_data' => ['invoice_no' => 'SUP-INV-4471', 'invoice_date' => '2026-10-05', 'amount' => '1000.00', 'file_path' => $filePath],
            'receipts' => [
                ['line_id' => $line->id, 'batch_no' => 'BATCH-001', 'exp_date' => '2027-12-31'],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.supplier_invoice.invoice_no', 'SUP-INV-4471');
        $response->assertJsonPath('data.supplier_invoice.invoice_date', '2026-10-05');
        $response->assertJsonPath('data.supplier_invoice.amount', '1000.00');
        $response->assertJsonPath('data.supplier_invoice.file_path', $filePath);

        $this->get("/api/v1/purchase-orders/{$po->id}/invoice")
            ->assertOk()
            ->assertDownload("supplier-invoice-{$po->id}.pdf");
    }

    public function test_invoice_data_without_an_invoice_number_is_rejected(): void
    {
        [$tenant, $po, $line] = $this->arrange();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'invoice_data' => ['invoice_date' => '2026-10-05', 'file_path' => 'purchase-order-invoices/nope.pdf'],
            'receipts' => [
                ['line_id' => $line->id, 'batch_no' => 'BATCH-001', 'exp_date' => '2027-12-31'],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['invoice_data.invoice_no', 'invoice_data.file_path']);
        $this->assertFalse($po->fresh()->stock_added);
    }

    public function test_missing_expiry_date_is_rejected(): void
    {
        [$tenant, $po, $line] = $this->arrange();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'receipts' => [
                ['line_id' => $line->id, 'batch_no' => 'BATCH-001'],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['receipts.0.exp_date']);
    }

    public function test_role_without_approve_permission_is_forbidden(): void
    {
        [$tenant, $po, $line] = $this->arrange();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Customer Service');
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'receipts' => [
                ['line_id' => $line->id, 'batch_no' => 'BATCH-001', 'exp_date' => '2027-12-31'],
            ],
        ]);

        $response->assertForbidden();
    }

    /**
     * @return array{0: Tenant, 1: PurchaseOrder, 2: PurchaseOrderLine, 3: Product, 4: Warehouse}
     */
    private function arrange(): array
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $supplier = Supplier::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $product = Product::factory()->recycle($tenant)->create();

        $po = PurchaseOrder::factory()->recycle([$tenant, $supplier, $warehouse])->create([
            'subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000,
        ]);
        $line = PurchaseOrderLine::factory()->for($po, 'purchaseOrder')->create([
            'product_id' => $product->id, 'qty_cartons' => 10, 'cost_per_carton' => 100, 'total' => 1000,
        ]);

        return [$tenant, $po, $line, $product, $warehouse];
    }
}
