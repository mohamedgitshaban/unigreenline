<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\Supplier;
use Tests\Concerns\BuildsWorkbooks;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\Concerns\ReadsJournal;
use Tests\TestCase;

class PurchaseOrderImportTest extends TestCase
{
    use BuildsWorkbooks, EnsuresLedgerAccounts, ReadsJournal, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
    }

    public function test_the_entry_of_an_imported_order_names_the_order_and_returns_it_in_full(): void
    {
        $this->actingAsRole('Administrator');
        Supplier::factory()->recycle($this->tenant)->create(['name' => 'Interpharma']);
        Product::factory()->recycle($this->tenant)->create(['sku' => 'IP-110894']);
        Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Main Warehouse']);
        $template = $this->get('/api/v1/purchase-orders/import-template')->assertOk();

        $this->postJson('/api/v1/purchase-orders/import', ['file' => $this->templateAsUpload($template)])->assertOk();

        $order = PurchaseOrder::query()->firstOrFail();
        $this->assertDatabaseHas('journal_entries', [
            'ref' => $order->id, 'ref_type' => 'purchase_order', 'description' => 'Production order MO-0114-505 (imported, booked as opening balance)',
            'description_key' => 'accounting.journal.imported_purchase_order',
        ]);
        $entry = $this->journalEntriesOf($this->tenant, $order->id)->sole();
        $this->assertSame($order->id, $entry['reference']['document']['id']);
    }

    public function test_the_template_downloads_and_imports_back_as_it_is(): void
    {
        $this->actingAsRole('Administrator');
        Supplier::factory()->recycle($this->tenant)->create(['name' => 'Interpharma']);
        Product::factory()->recycle($this->tenant)->create(['sku' => 'IP-110894']);
        Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Main Warehouse']);

        $template = $this->get('/api/v1/purchase-orders/import-template')->assertOk()->assertDownload('purchase-orders-import-template.xlsx');

        $this->postJson('/api/v1/purchase-orders/import', ['file' => $this->templateAsUpload($template)])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('warnings', []);

        $order = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('received', $order->status);
        $this->assertSame('Production order MO-0114-505', $order->notes);
        $this->assertSame('32781.00', $order->total);

        $batch = InventoryBatch::query()->where('batch_no', 'MO-0114-505')->firstOrFail();
        $this->assertSame(300, $batch->qty_cartons);
        $this->assertSame('109.27', $batch->cost_per_carton);
        $this->assertSame('2026-06-08', $batch->exp_date->toDateString());
        $this->assertSame('32781.00', Account::query()->where('code', '1300')->firstOrFail()->balance);
    }

    public function test_a_batch_without_an_expiry_date_expires_24_months_after_delivery(): void
    {
        $this->actingAsRole('Administrator');
        $this->masters();
        $csv = "PO Number,Supplier,Product Code,Quantity,Cost Per Unit,Delivery Date\nMO-1,Interpharma,IP-1,10,5.5,2025-03-31\n";

        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', $csv)])->assertOk();

        $this->assertSame('2027-03-31', InventoryBatch::query()->firstOrFail()->exp_date->toDateString());
        $this->assertSame(Warehouse::query()->where('name', 'Main Warehouse')->value('id'), InventoryBatch::query()->firstOrFail()->warehouse_id);
    }

    public function test_unknown_suppliers_products_and_warehouses_are_reported_by_row_and_nothing_is_imported(): void
    {
        $this->actingAsRole('Administrator');
        $this->masters();
        $csv = "PO Number,Supplier,Product Code,Quantity,Cost Per Unit,Delivery Date,Warehouse\n"
            ."MO-1,Interpharma,IP-1,10,5,2025-03-31,\n"
            ."MO-2,Ghost Co,IP-1,10,5,2025-03-31,\n"
            ."MO-3,Interpharma,NOPE,10,5,2025-03-31,\n"
            ."MO-4,Interpharma,IP-1,10,5,2025-03-31,Nowhere\n";

        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', $csv)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.row', 3)
            ->assertJsonPath('errors.0.errors.supplier.0', 'No supplier named "Ghost Co".')
            ->assertJsonPath('errors.1.errors.product_code.0', 'No product with code "NOPE". Import the products first.')
            ->assertJsonPath('errors.2.errors.warehouse.0', 'No warehouse named "Nowhere".');

        $this->assertSame(0, PurchaseOrder::query()->count());
        $this->assertSame(0, InventoryBatch::query()->count());
    }

    public function test_an_order_already_imported_is_skipped_and_a_non_whole_quantity_is_rejected(): void
    {
        $this->actingAsRole('Administrator');
        $this->masters();
        $csv = "PO Number,Supplier,Product Code,Quantity,Cost Per Unit,Delivery Date\nMO-1,Interpharma,IP-1,10,5,2025-03-31\n";
        $file = fn () => UploadedFile::fake()->createWithContent('po.csv', $csv);

        $this->postJson('/api/v1/purchase-orders/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 1);
        $this->postJson('/api/v1/purchase-orders/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 0)->assertJsonPath('skipped', 1);

        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', "PO Number,Supplier,Product Code,Quantity,Cost Per Unit,Delivery Date\nMO-2,Interpharma,IP-1,2.5,5,2025-03-31\n")])
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => [['row', 'errors' => ['quantity']]]]);

        $this->assertSame(1, PurchaseOrder::query()->count());
        $this->assertSame(10, (int) InventoryBatch::query()->sum('qty_cartons'));
    }

    public function test_only_users_who_can_add_purchase_orders_can_import_or_get_the_template(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->getJson('/api/v1/purchase-orders/import-template')->assertForbidden();
        $this->postJson('/api/v1/purchase-orders/import', ['file' => UploadedFile::fake()->createWithContent('po.csv', "PO Number\n")])->assertForbidden();
    }

    private function masters(): void
    {
        Supplier::factory()->recycle($this->tenant)->create(['name' => 'Interpharma']);
        Product::factory()->recycle($this->tenant)->create(['sku' => 'IP-1']);
        Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Main Warehouse']);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
