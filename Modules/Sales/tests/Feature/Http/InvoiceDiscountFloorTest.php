<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A discount on the whole invoice is shared out over its lines in proportion to their value, and what each line is
 * left at must still reach the product's minimum selling price, the same rule a discount on one line is held to.
 */
class InvoiceDiscountFloorTest extends TestCase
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
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 10000000]);
        // A carton of 10 packs sold at 100 a pack, never below 80 a pack: 3 cartons are 3,000 and cannot go under 2,400.
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 10, 'pack_selling_price' => 100, 'min_selling_price' => 80, 'tax_pct' => 0]);
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(50)->create();
        $this->ensureLedgerAccounts($this->tenant);

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_a_discount_that_takes_the_line_under_its_minimum_price_is_refused(): void
    {
        $this->order(['invoice_discount' => 1000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_discount']);

        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_a_discount_that_leaves_the_line_exactly_at_its_minimum_is_accepted_and_one_more_is_not(): void
    {
        $this->order(['invoice_discount' => 600])->assertCreated()->assertJsonPath('data.total', '2400.00');

        $this->order(['invoice_discount' => 601])->assertUnprocessable()->assertJsonValidationErrors(['invoice_discount']);
    }

    public function test_a_percentage_discount_is_held_to_the_same_minimum(): void
    {
        $this->order(['invoice_discount_pct' => 25])->assertUnprocessable()->assertJsonValidationErrors(['invoice_discount']);

        $this->order(['invoice_discount_pct' => 20])->assertCreated()->assertJsonPath('data.total', '2400.00');
    }

    public function test_changing_the_discount_of_a_draft_order_is_held_to_the_minimum_too(): void
    {
        $id = $this->order([])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/sales-orders/{$id}", ['invoice_discount' => 1000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_discount']);

        $this->putJson("/api/v1/sales-orders/{$id}", ['invoice_discount' => 600])->assertOk()->assertJsonPath('data.total', '2400.00');
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'invoice_discount' => '600.00']);
    }

    public function test_a_discount_larger_than_the_invoice_is_refused_even_for_a_product_with_no_minimum(): void
    {
        $this->product->update(['min_selling_price' => null]);

        $this->order(['invoice_discount' => 3000.01])->assertUnprocessable()->assertJsonValidationErrors(['invoice_discount']);
        $this->order(['invoice_discount' => 3000])->assertCreated()->assertJsonPath('data.total', '0.00');
    }

    /**
     * An order of 3 cartons at the list price of 1,000 a carton.
     *
     * @param  array<string, mixed>  $extra  Header fields such as the invoice discount.
     */
    private function order(array $extra): TestResponse
    {
        return $this->postJson('/api/v1/sales-orders', $extra + [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-23',
            'payment_method_id' => null,
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 3, 'unit' => 'Carton', 'unit_price' => 1000]],
        ]);
    }
}
