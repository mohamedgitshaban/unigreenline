<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use App\Exports\GenericExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * What the buyer still has to buy: products whose usable stock is under their minimum, with what is already on order.
 */
class ReorderSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $main;

    private Warehouse $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-24 09:00:00');
        $this->tenant = Tenant::factory()->create();
        $this->main = Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Main']);
        $this->branch = Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Branch']);
    }

    public function test_a_product_under_its_minimum_is_listed_with_its_usable_stock_what_is_on_order_and_what_to_buy(): void
    {
        $supplier = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Nile Pharma']);
        $tonic = Product::factory()->recycle($this->tenant)->create(['name' => 'Tonic', 'supplier_id' => $supplier->id, 'min_stock_cartons' => 20, 'lead_time_days' => 14]);
        $this->batch($tonic, $this->main, 5, '2027-06-30');
        $this->batch($tonic, $this->branch, 2, '2027-06-30');
        $this->batch($tonic, $this->main, 3, '2027-06-30', isFreeGift: true);
        $this->batch($tonic, $this->main, 4, '2026-12-23');
        $this->order($this->main, $tonic, 6, 'sent');
        $this->order($this->main, $tonic, 50, 'received');
        $this->order($this->main, $tonic, 40, 'cancelled');
        $this->actingAsRole('Purchasing');

        $response = $this->getJson('/api/v1/reorder-suggestions')->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.id', $tonic->id)
            ->assertJsonPath('data.0.product.name', 'Tonic')
            ->assertJsonPath('data.0.supplier.id', $supplier->id)
            ->assertJsonPath('data.0.supplier.name', 'Nile Pharma')
            ->assertJsonPath('data.0.lead_time_days', 14)
            ->assertJsonPath('data.0.min_stock_cartons', 20)
            ->assertJsonPath('data.0.on_hand_cartons', 7)
            ->assertJsonPath('data.0.on_order_cartons', 6)
            ->assertJsonPath('data.0.suggested_cartons', 7)
            ->assertJsonPath('data.0.covered_by_open_orders', false);
    }

    public function test_a_product_that_open_orders_will_cover_is_still_listed_but_marked_with_nothing_to_buy(): void
    {
        $tonic = Product::factory()->recycle($this->tenant)->create(['min_stock_cartons' => 20]);
        $this->batch($tonic, $this->main, 5, '2027-06-30');
        $this->order($this->main, $tonic, 15, 'pending_pricing');
        $this->order($this->branch, $tonic, 4, 'draft');
        $this->actingAsRole('Purchasing');

        $this->getJson('/api/v1/reorder-suggestions')
            ->assertOk()
            ->assertJsonPath('data.0.on_order_cartons', 19)
            ->assertJsonPath('data.0.suggested_cartons', 0)
            ->assertJsonPath('data.0.covered_by_open_orders', true);
    }

    public function test_products_with_enough_stock_no_minimum_or_that_are_inactive_or_another_companys_are_left_out(): void
    {
        $enough = Product::factory()->recycle($this->tenant)->create(['min_stock_cartons' => 10]);
        $this->batch($enough, $this->main, 10, '2027-06-30');
        Product::factory()->recycle($this->tenant)->create(['min_stock_cartons' => 0]);
        Product::factory()->recycle($this->tenant)->create(['min_stock_cartons' => 10, 'active' => false]);
        Product::factory()->create(['min_stock_cartons' => 10]);
        $this->actingAsRole('Purchasing');

        $this->getJson('/api/v1/reorder-suggestions')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_biggest_gap_is_listed_first(): void
    {
        $small = Product::factory()->recycle($this->tenant)->create(['name' => 'Small gap', 'min_stock_cartons' => 10]);
        $big = Product::factory()->recycle($this->tenant)->create(['name' => 'Big gap', 'min_stock_cartons' => 30]);
        $covered = Product::factory()->recycle($this->tenant)->create(['name' => 'Covered', 'min_stock_cartons' => 50]);
        $this->order($this->main, $covered, 50, 'sent');
        $this->actingAsRole('Purchasing');

        $names = collect($this->getJson('/api/v1/reorder-suggestions')->assertOk()->json('data'))->pluck('product.name')->all();

        $this->assertSame(['Big gap', 'Small gap', 'Covered'], $names);
    }

    public function test_a_warehouse_can_be_chosen_to_count_only_its_own_stock_and_orders(): void
    {
        $tonic = Product::factory()->recycle($this->tenant)->create(['min_stock_cartons' => 20]);
        $this->batch($tonic, $this->main, 12, '2027-06-30');
        $this->batch($tonic, $this->branch, 8, '2027-06-30');
        $this->order($this->main, $tonic, 3, 'draft');
        $this->order($this->branch, $tonic, 5, 'draft');
        $this->actingAsRole('Purchasing');

        $this->getJson("/api/v1/reorder-suggestions?warehouse_id={$this->branch->id}")
            ->assertOk()
            ->assertJsonPath('data.0.on_hand_cartons', 8)
            ->assertJsonPath('data.0.on_order_cartons', 5)
            ->assertJsonPath('data.0.suggested_cartons', 7);
    }

    public function test_a_warehouse_of_another_company_is_refused_with_422(): void
    {
        $foreign = Warehouse::factory()->create();
        $this->actingAsRole('Purchasing');

        $this->getJson("/api/v1/reorder-suggestions?warehouse_id={$foreign->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('warehouse_id');
    }

    public function test_the_list_can_be_narrowed_to_one_supplier_or_searched_by_name(): void
    {
        $nile = Supplier::factory()->recycle($this->tenant)->create();
        $delta = Supplier::factory()->recycle($this->tenant)->create();
        Product::factory()->recycle($this->tenant)->create(['name' => 'Tonic', 'supplier_id' => $nile->id]);
        Product::factory()->recycle($this->tenant)->create(['name' => 'Vaccine', 'supplier_id' => $delta->id]);
        $this->actingAsRole('Purchasing');

        $bySupplier = $this->getJson("/api/v1/reorder-suggestions?filter[supplier_id]={$nile->id}")->assertOk();
        $byName = $this->getJson('/api/v1/reorder-suggestions?search=vacc')->assertOk();

        $this->assertSame(['Tonic'], collect($bySupplier->json('data'))->pluck('product.name')->all());
        $this->assertSame(['Vaccine'], collect($byName->json('data'))->pluck('product.name')->all());
    }

    public function test_a_role_without_the_permission_is_forbidden_with_403(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->getJson('/api/v1/reorder-suggestions')->assertForbidden();
    }

    public function test_a_request_without_a_token_is_refused_with_401(): void
    {
        $this->getJson('/api/v1/reorder-suggestions')->assertUnauthorized();
    }

    public function test_the_administrator_can_export_the_list(): void
    {
        Excel::fake();
        $tonic = Product::factory()->recycle($this->tenant)->create(['name' => 'Tonic', 'min_stock_cartons' => 20]);
        $this->batch($tonic, $this->main, 5, '2027-06-30');
        $this->actingAsRole('Administrator');

        $this->get('/api/v1/reorder-suggestions?export=xlsx')->assertOk();

        Excel::matchByRegex();
        Excel::assertDownloaded('/reorder-suggestions-.*\.xlsx/', function (GenericExport $export) {
            $this->assertSame('Tonic', $export->collection()->first()[0]);

            return true;
        });
    }

    public function test_the_purchasing_role_cannot_export_the_list(): void
    {
        $this->actingAsRole('Purchasing');

        $this->get('/api/v1/reorder-suggestions?export=xlsx')->assertForbidden();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    private function batch(Product $product, Warehouse $warehouse, int $cartons, string $expiresOn, bool $isFreeGift = false): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $product, $warehouse])->create([
            'qty_cartons' => $cartons, 'exp_date' => $expiresOn, 'is_free_gift' => $isFreeGift,
        ]);
    }

    private function order(Warehouse $warehouse, Product $product, int $cartons, string $status): PurchaseOrder
    {
        $order = PurchaseOrder::factory()->recycle([$this->tenant, $warehouse])->create(['status' => $status]);
        PurchaseOrderLine::factory()->for($order, 'purchaseOrder')->create(['product_id' => $product->id, 'qty_cartons' => $cartons, 'total' => 0]);

        return $order;
    }
}
