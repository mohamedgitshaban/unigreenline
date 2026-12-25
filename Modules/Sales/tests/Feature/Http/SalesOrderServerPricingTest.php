<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\AuditLog;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\ProductUnitService;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * The price of a line is the product's price for the unit it is sold in, worked out by the server: the price of its
 * smallest unit times what the chosen unit holds. A price that came with the request is taken only when it is that
 * price, or from an administrator, who may set another and is recorded doing so.
 */
class SalesOrderServerPricingTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    /** A carton of 10 packs; a pack costs the customer 100, a carton 1,000; 14% VAT. */
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 10000000]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10, 'pack_selling_price' => 100, 'min_selling_price' => 80, 'tax_pct' => 14]);
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(50)->create();
        $this->ensureLedgerAccounts($this->tenant);
    }

    public function test_fifteen_packs_are_priced_at_the_pack_price_not_the_carton_price(): void
    {
        $this->actingAsRole('Sales Rep');

        // The form left the carton's price in the field.
        $this->order([['unit' => 'Pack', 'qty' => 15, 'unit_price' => 1000]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.unit_price']);

        $id = $this->order([['unit' => 'Pack', 'qty' => 15]])
            ->assertCreated()
            ->assertJsonPath('data.subtotal', '1500.00')
            ->assertJsonPath('data.tax_amount', '210.00')
            ->assertJsonPath('data.total', '1710.00')
            ->json('data.id');

        $this->assertSame('100.00', $this->priceOfFirstLine($id));
    }

    public function test_two_cartons_are_priced_at_the_carton_price(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->order([['unit' => 'Carton', 'qty' => 2]])
            ->assertCreated()
            ->assertJsonPath('data.subtotal', '2000.00')
            ->assertJsonPath('data.tax_amount', '280.00')
            ->assertJsonPath('data.total', '2280.00');
    }

    public function test_the_price_the_server_would_have_used_is_accepted_when_sent(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->order([['unit' => 'Pack', 'qty' => 15, 'unit_price' => 100]])->assertCreated()->assertJsonPath('data.subtotal', '1500.00');
        $this->order([['unit' => 'Carton', 'qty' => 1, 'unit_price' => 1000]])->assertCreated()->assertJsonPath('data.subtotal', '1000.00');
    }

    public function test_a_line_discount_still_applies_on_top_of_the_server_price(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->order([['unit' => 'Carton', 'qty' => 2, 'discount_pct' => 10]])->assertCreated()->assertJsonPath('data.subtotal', '1800.00');
    }

    public function test_a_tampered_price_is_not_saved_even_when_it_is_lower(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->order([['unit' => 'Carton', 'qty' => 2, 'unit_price' => 900]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.unit_price']);

        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertDatabaseCount('sales_order_lines', 0);
    }

    public function test_every_unit_of_a_product_with_three_levels_is_priced_from_its_smallest_unit(): void
    {
        $this->actingAsRole('Sales Rep');
        $bottle = Unit::factory()->recycle($this->tenant)->create(['name' => 'Bottle']);
        $carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
        $shekara = Unit::factory()->recycle($this->tenant)->create(['name' => 'Shekara']);
        // Bottle 1 → Carton 20 bottles → Shekara 10 cartons = 200 bottles, at 10 a bottle.
        $product = Product::factory()->recycle($this->tenant)->create(['pack_selling_price' => 10, 'min_selling_price' => null, 'tax_pct' => 0]);
        app(ProductUnitService::class)->sync($product, [
            ['unit_id' => $bottle->id],
            ['unit_id' => $carton->id, 'contains' => 20],
            ['unit_id' => $shekara->id, 'contains' => 10],
        ]);
        InventoryBatch::factory()->recycle([$this->tenant, $product, $this->warehouse])->withQtyCartons(50)->create();

        foreach ([[$bottle, 10], [$carton, 200], [$shekara, 2000]] as [$unit, $price]) {
            $id = $this->order([['product_id' => $product->id, 'unit_id' => $unit->id, 'qty' => 1]])->assertCreated()->json('data.id');

            $this->assertSame(number_format($price, 2, '.', ''), $this->priceOfFirstLine($id));
        }
    }

    public function test_the_quick_sale_and_an_edit_are_priced_by_the_server_too(): void
    {
        $this->actingAsRole('Sales Rep');
        $line = ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'unit' => 'Pack', 'qty' => 15];

        $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $this->customer->id, 'order_date' => '2026-12-23', 'payment_method_id' => null, 'lines' => [$line + ['unit_price' => 1000]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.unit_price']);

        $id = $this->order([['unit' => 'Carton', 'qty' => 1]])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/sales-orders/{$id}", ['lines' => [$line + ['unit_price' => 1000]]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.unit_price']);
        $this->putJson("/api/v1/sales-orders/{$id}", ['lines' => [$line]])->assertOk()->assertJsonPath('data.subtotal', '1500.00');
    }

    public function test_an_administrator_may_set_another_price_and_it_is_recorded(): void
    {
        $this->actingAsRole('Administrator');

        $id = $this->order([['unit' => 'Carton', 'qty' => 2, 'unit_price' => 900]])
            ->assertCreated()
            ->assertJsonPath('data.subtotal', '1800.00')
            ->json('data.id');

        $audit = AuditLog::query()->where('entity_type', 'SalesOrder')->where('entity_id', $id)->where('operation', 'INSERT')->sole();
        $this->assertSame('1', (string) ($audit->new_values['manual_prices'] ?? null));
    }

    public function test_gift_lines_stay_free(): void
    {
        $this->actingAsRole('Sales Rep');

        $this->order([['unit' => 'Carton', 'qty' => 1], ['unit' => 'Carton', 'qty' => 1, 'is_gift' => true]])
            ->assertUnprocessable();

        // A gift draws on gift stock, which this product has none of; what matters is that no price was demanded of it.
        $this->assertDatabaseCount('sales_orders', 0);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines  Each filled in with the product and warehouse unless it says otherwise.
     */
    private function order(array $lines): TestResponse
    {
        return $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-23',
            'payment_method_id' => null,
            'lines' => array_map(fn (array $line) => $line + ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id], $lines),
        ]);
    }

    private function priceOfFirstLine(string $orderId): string
    {
        return $this->getJson("/api/v1/sales-orders/{$orderId}/lines")->assertOk()->json('data.0.unit_price');
    }

    private function actingAsRole(string $role): void
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        $this->warehouse->users()->syncWithoutDetaching([$user->id]);
        Sanctum::actingAs($user);
    }
}
