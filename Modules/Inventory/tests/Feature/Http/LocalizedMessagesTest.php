<?php

namespace Modules\Inventory\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Tests\TestCase;

/**
 * The human-readable strings of the inventory endpoints follow the `Accept-Language` header; codes and
 * user-entered names never change.
 */
class LocalizedMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Main']);
        $this->product = Product::factory()->recycle($this->tenant)->create(['name' => 'Ivermectin']);
    }

    public function test_a_movement_type_label_is_translated_but_its_code_is_not(): void
    {
        $this->actingAsRole('Administrator');
        StockMovement::factory()->recycle([$this->tenant, $this->warehouse, $this->product])->create(['type' => 'sale', 'qty_cartons' => -3]);

        $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'sale')
            ->assertJsonPath('data.0.type_label', 'Sale')
            ->assertJsonPath('data.0.product.name', 'Ivermectin');

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'sale')
            ->assertJsonPath('data.0.type_label', 'بيع')
            ->assertJsonPath('data.0.product.name', 'Ivermectin');
    }

    public function test_a_movement_type_without_a_translation_is_shown_as_its_code(): void
    {
        $this->actingAsRole('Administrator');
        StockMovement::factory()->recycle([$this->tenant, $this->warehouse, $this->product])->create(['type' => 'something_new']);

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements")
            ->assertJsonPath('data.0.type_label', 'something_new');
    }

    public function test_returns_422_with_the_validation_message_and_field_name_in_arabic(): void
    {
        $this->actingAsRole('Administrator');

        $this->postJson('/api/v1/units', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'The name field is required.']);

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->postJson('/api/v1/units', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'الحقل الاسم مطلوب.']);
    }

    public function test_returns_422_with_the_custom_validation_message_in_arabic(): void
    {
        $this->product->update(['active' => false]);
        $this->actingAsRole('Administrator');
        $payload = ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'batch_no' => 'B-1', 'qty_cartons' => 5];

        $this->postJson('/api/v1/inventory/grn', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id' => 'This product is inactive or does not exist, so it cannot be used.']);

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->postJson('/api/v1/inventory/grn', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id' => 'هذا المنتج غير نشط أو غير موجود، لذلك لا يمكن استخدامه.']);
    }

    public function test_returns_422_with_the_insufficient_stock_message_in_arabic_and_the_shortfall_unchanged(): void
    {
        $this->actingAsRole('Administrator');
        $to = Warehouse::factory()->recycle($this->tenant)->create();
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->create(['batch_no' => 'B-1', 'qty_cartons' => 5]);
        $payload = ['product_id' => $this->product->id, 'from_warehouse_id' => $this->warehouse->id, 'to_warehouse_id' => $to->id, 'batch_no' => 'B-1', 'qty_cartons' => 20];

        $this->postJson('/api/v1/transfers', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Insufficient stock to satisfy every line.');

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->postJson('/api/v1/transfers', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'المخزون غير كافٍ لتلبية جميع البنود.')
            ->assertJsonPath('shortfalls.0.needed', 20)
            ->assertJsonPath('shortfalls.0.available', 5)
            ->assertJsonPath('shortfalls.0.product_name', 'Ivermectin');
    }

    public function test_returns_422_with_the_unit_conversion_message_in_each_language(): void
    {
        $this->actingAsRole('Administrator');
        $foreignUnit = Unit::factory()->recycle($this->tenant)->create(['name' => 'Pallet']);
        $payload = ['warehouse_id' => $this->warehouse->id, 'source' => 'purchasing', 'product_id' => $this->product->id, 'unit_id' => $foreignUnit->id, 'qty' => 3];

        $this->postJson('/api/v1/stock-requests', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_id' => "That unit is not one of Ivermectin's packaging units."]);

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->postJson('/api/v1/stock-requests', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_id' => 'هذه الوحدة ليست من وحدات تعبئة Ivermectin.']);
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
