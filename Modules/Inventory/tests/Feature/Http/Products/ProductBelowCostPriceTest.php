<?php

namespace Modules\Inventory\Tests\Feature\Http\Products;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\Unit;
use Tests\TestCase;

/**
 * A selling price under the cost is allowed, but only when the person saving it has been told and says so
 * (`confirm_below_cost`): it is a warning that needs a yes, not a ban. A price at or above the cost needs nothing, and
 * a product that is already below cost is not asked about again when something else about it is edited.
 */
class ProductBelowCostPriceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private ProductCategory $category;

    private Unit $vial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->category = ProductCategory::factory()->recycle($this->tenant)->create();
        $this->vial = Unit::factory()->recycle($this->tenant)->create(['name' => 'Vial']);
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_a_product_priced_under_its_cost_is_not_saved_until_it_is_confirmed(): void
    {
        $this->postJson('/api/v1/products', $this->payload(cost: 30, selling: 20))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_below_cost']);

        $this->assertSame(0, Product::query()->count());
    }

    public function test_a_confirmed_below_cost_price_is_saved_as_typed(): void
    {
        $this->postJson('/api/v1/products', $this->payload(cost: 30, selling: 20) + ['confirm_below_cost' => true])
            ->assertCreated();

        $product = Product::query()->sole();
        $this->assertEquals(30, $product->pack_cost_price);
        $this->assertEquals(20, $product->pack_selling_price);
    }

    public function test_a_price_equal_to_the_cost_needs_no_confirmation(): void
    {
        $this->postJson('/api/v1/products', $this->payload(cost: 30, selling: 30))->assertCreated();
    }

    public function test_the_cost_is_not_named_in_the_warning_because_not_everyone_may_see_it(): void
    {
        $message = $this->postJson('/api/v1/products', $this->payload(cost: 30.55, selling: 20))->json('errors.confirm_below_cost.0');

        $this->assertStringNotContainsString('30.55', $message);
    }

    public function test_lowering_the_price_of_a_product_under_its_cost_asks_for_confirmation(): void
    {
        $product = $this->product(cost: 30, selling: 40);

        $this->putJson("/api/v1/products/{$product->id}", ['pack_selling_price' => 25])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_below_cost']);
        $this->assertEquals(40, $product->fresh()->pack_selling_price);

        $this->putJson("/api/v1/products/{$product->id}", ['pack_selling_price' => 25, 'confirm_below_cost' => true])->assertOk();
        $this->assertEquals(25, $product->fresh()->pack_selling_price);
    }

    public function test_raising_the_cost_above_the_price_asks_for_confirmation(): void
    {
        $product = $this->product(cost: 30, selling: 40);

        $this->putJson("/api/v1/products/{$product->id}", ['pack_cost_price' => 45])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_below_cost']);
    }

    public function test_editing_something_else_on_a_product_already_below_cost_does_not_ask_again(): void
    {
        $product = $this->product(cost: 30, selling: 20);

        $this->putJson("/api/v1/products/{$product->id}", ['name' => 'Renamed'])->assertOk();
        // A form that sends every field back, with the prices as they were, is not changing them either.
        $this->putJson("/api/v1/products/{$product->id}", ['name' => 'Renamed again', 'pack_cost_price' => 30, 'pack_selling_price' => 20])->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(float $cost, float $selling): array
    {
        return [
            'category_id' => $this->category->id,
            'name' => 'Vitamin C',
            'units' => [['unit_id' => $this->vial->id]],
            'pack_cost_price' => $cost,
            'pack_selling_price' => $selling,
        ];
    }

    private function product(float $cost, float $selling): Product
    {
        return Product::factory()->recycle([$this->tenant, $this->category])->create(['pack_cost_price' => $cost, 'pack_selling_price' => $selling]);
    }
}
