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
 * The messages of the sales-order endpoints follow the `Accept-Language` header, while the amounts and ids
 * that come with them stay as they are.
 */
class LocalizedMessagesTest extends TestCase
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
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 100, 'balance' => 100]);
        $this->product = Product::factory()->listedAt(100)->recycle($this->tenant)->create(['tax_pct' => 0]);
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(10)->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->actingAsRole('Sales Manager');
    }

    public function test_returns_422_with_the_credit_limit_message_in_english_without_a_header(): void
    {
        $this->postOrder()
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This order would push the customer over their credit limit.')
            ->assertJsonPath('customer_id', $this->customer->id)
            ->assertJsonPath('credit_limit', 100);

        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_returns_422_with_the_credit_limit_message_in_arabic(): void
    {
        $this->postOrder(['Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'هذا الطلب سيتجاوز بالعميل حد الائتمان المسموح له.')
            ->assertJsonPath('customer_id', $this->customer->id)
            ->assertJsonPath('credit_limit', 100)
            ->assertJsonPath('current_balance', 100);

        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_returns_422_with_the_minimum_price_message_in_each_language(): void
    {
        $this->customer->update(['credit_limit' => 100000, 'balance' => 0]);
        $this->product->update(['min_selling_price' => 8, 'carton_qty' => 30]);
        // Only an administrator may send a price other than the list price, so the floor is tried as one.
        $this->actingAsRole('Administrator');
        $lines = [['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 1, 'unit' => 'Carton', 'unit_price' => 1]];

        $this->postOrder([], ['lines' => $lines])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.unit_price' => 'The price after discount cannot be below the minimum selling price of 240 for this unit.']);

        $this->postOrder(['Accept-Language' => 'ar'], ['lines' => $lines])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.unit_price' => 'لا يمكن أن يقل السعر بعد الخصم عن الحد الأدنى لسعر البيع وهو 240 لهذه الوحدة.']);
    }

    public function test_returns_422_with_the_required_field_message_and_field_name_in_arabic(): void
    {
        $this->postOrder(['Accept-Language' => 'ar'], ['customer_id' => null, 'lines' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_id' => 'الحقل العميل مطلوب.', 'lines' => 'الحقل البنود مطلوب.']);
    }

    public function test_returns_403_with_the_message_in_arabic_when_the_role_lacks_the_permission(): void
    {
        $this->actingAsRole('Customer Service');

        $this->postOrder(['Accept-Language' => 'ar'])
            ->assertForbidden()
            ->assertExactJson(['message' => 'هذا الإجراء غير مصرّح به.']);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $overrides
     */
    private function postOrder(array $headers = [], array $overrides = []): TestResponse
    {
        return $this->withHeaders($headers)->postJson('/api/v1/sales-orders', $overrides + [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => null,
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 4, 'unit' => 'Carton', 'unit_price' => 100]],
        ]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        $this->warehouse->users()->attach($user);
        Sanctum::actingAs($user);

        return $user;
    }
}
