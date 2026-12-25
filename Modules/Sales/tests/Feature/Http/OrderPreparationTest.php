<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Models\SalesOrder;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * Before an order can be invoiced the warehouse has to say every item is ready, or say an item is short so an
 * administrator can move it to another warehouse that has it.
 */
class OrderPreparationTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private Product $product;

    private Warehouse $north;

    private Warehouse $south;

    private User $rep;

    private User $northStaff;

    private User $southStaff;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->customer = Customer::factory()->recycle($this->tenant)->create();
        $this->product = Product::factory()->listedAt(65)->recycle($this->tenant)->create();
        $this->north = Warehouse::factory()->recycle($this->tenant)->create();
        $this->south = Warehouse::factory()->recycle($this->tenant)->create();
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->north])->withQtyCartons(100)->create();
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->south])->withQtyCartons(100)->create();

        $this->rep = $this->user('Sales Rep');
        $this->northStaff = $this->user('Warehouse Employee');
        $this->north->users()->attach($this->northStaff);
        $this->southStaff = $this->user('Warehouse Employee');
        $this->south->users()->attach($this->southStaff);
        $this->admin = $this->user('Administrator');
    }

    public function test_a_new_order_waits_for_the_warehouse_and_cannot_be_invoiced_yet(): void
    {
        $order = $this->orderFor([$this->north]);
        Sanctum::actingAs($this->rep);

        $this->getJson("/api/v1/sales-orders/{$order->id}")->assertOk()->assertJsonPath('data.readiness', 'pending');
        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The warehouse has not confirmed that every item of this order is ready.');

        $this->assertSame('draft', $order->fresh()->status);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertFalse($order->fresh()->stock_deducted);
    }

    public function test_the_warehouse_marks_the_items_ready_and_the_order_can_then_be_invoiced(): void
    {
        $order = $this->orderFor([$this->north]);
        Sanctum::actingAs($this->northStaff);

        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")
            ->assertOk()
            ->assertJsonPath('data.readiness', 'ready')
            ->assertJsonPath('data.lines.0.fulfilment_status', 'ready');

        Sanctum::actingAs($this->rep);
        $this->getJson("/api/v1/sales-orders/{$order->id}")->assertJsonPath('data.readiness', 'ready');
        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])->assertOk();
        $this->assertDatabaseHas('invoices', ['so_id' => $order->id]);
        $this->assertSame(95, (int) InventoryBatch::query()->where('warehouse_id', $this->north->id)->sum('qty_cartons'));
    }

    public function test_the_rep_is_told_when_everything_is_ready(): void
    {
        $order = $this->orderFor([$this->north]);
        Sanctum::actingAs($this->northStaff);

        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertOk();

        $this->assertDatabaseHas('notifications', ['user_id' => $this->rep->id, 'type' => 'order.ready', 'link_id' => $order->id]);
    }

    public function test_an_order_drawing_from_two_warehouses_is_ready_only_when_both_say_so(): void
    {
        $order = $this->orderFor([$this->north, $this->south]);

        Sanctum::actingAs($this->northStaff);
        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertOk()->assertJsonPath('data.readiness', 'pending');
        $this->assertDatabaseMissing('notifications', ['type' => 'order.ready', 'link_id' => $order->id]);

        Sanctum::actingAs($this->rep);
        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])->assertUnprocessable();

        Sanctum::actingAs($this->southStaff);
        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertOk()->assertJsonPath('data.readiness', 'ready');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->rep->id, 'type' => 'order.ready']);
    }

    public function test_the_warehouse_queue_shows_only_the_orders_with_items_in_its_own_warehouse(): void
    {
        $northOrder = $this->orderFor([$this->north]);
        $southOrder = $this->orderFor([$this->south]);
        Sanctum::actingAs($this->northStaff);

        $this->getJson('/api/v1/order-preparations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $northOrder->id)
            ->assertJsonCount(1, 'data.0.lines')
            ->assertJsonPath('data.0.lines.0.warehouse.id', $this->north->id)
            ->assertJsonPath('data.0.lines.0.warehouse.name', $this->north->name);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/order-preparations')->assertOk()->assertJsonCount(2, 'data');

        $this->postJson("/api/v1/order-preparations/{$southOrder->id}/ready")->assertOk();
        $this->getJson('/api/v1/order-preparations')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_staff_cannot_prepare_items_in_a_warehouse_that_is_not_theirs(): void
    {
        $order = $this->orderFor([$this->south]);
        Sanctum::actingAs($this->northStaff);

        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertForbidden();
        $this->postJson("/api/v1/order-preparations/{$order->id}/short", ['lines' => [['line_id' => $order->lines()->value('id')]]])->assertForbidden();
        $this->assertSame('pending', $order->lines()->value('fulfilment_status'));
    }

    public function test_the_sales_team_cannot_say_their_own_order_is_ready(): void
    {
        $order = $this->orderFor([$this->north]);

        foreach (['Sales Rep', 'Sales Manager'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertForbidden();
        }
    }

    public function test_the_warehouse_reports_an_item_short_and_the_admin_and_rep_are_told(): void
    {
        $order = $this->orderFor([$this->north]);
        $lineId = $order->lines()->value('id');
        Sanctum::actingAs($this->northStaff);

        $this->postJson("/api/v1/order-preparations/{$order->id}/short", ['lines' => [['line_id' => $lineId, 'note' => 'Only 2 cartons left on the shelf']]])
            ->assertOk()
            ->assertJsonPath('data.readiness', 'short')
            ->assertJsonPath('data.lines.0.fulfilment_status', 'short')
            ->assertJsonPath('data.lines.0.fulfilment_note', 'Only 2 cartons left on the shelf');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->admin->id, 'type' => 'order.short', 'link_id' => $order->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->rep->id, 'type' => 'order.short', 'link_id' => $order->id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $this->southStaff->id, 'type' => 'order.short']);

        Sanctum::actingAs($this->rep);
        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])->assertUnprocessable();
    }

    public function test_reporting_short_needs_at_least_one_of_the_orders_items(): void
    {
        $order = $this->orderFor([$this->north]);
        $other = $this->orderFor([$this->north]);
        Sanctum::actingAs($this->northStaff);

        $this->postJson("/api/v1/order-preparations/{$order->id}/short", ['lines' => []])->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->postJson("/api/v1/order-preparations/{$order->id}/short", ['lines' => [['line_id' => $other->lines()->value('id')]]])->assertUnprocessable();
    }

    public function test_the_admin_moves_a_short_item_to_a_warehouse_that_has_it_and_that_warehouse_prepares_it(): void
    {
        $order = $this->orderFor([$this->north]);
        $lineId = $order->lines()->value('id');
        Sanctum::actingAs($this->northStaff);
        $this->postJson("/api/v1/order-preparations/{$order->id}/short", ['lines' => [['line_id' => $lineId, 'note' => 'None left']]])->assertOk();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/order-preparations/{$order->id}/lines/{$lineId}/reassign", ['warehouse_id' => $this->south->id])
            ->assertOk()
            ->assertJsonPath('data.readiness', 'pending')
            ->assertJsonPath('data.lines.0.warehouse_id', $this->south->id)
            ->assertJsonPath('data.lines.0.fulfilment_status', 'pending')
            ->assertJsonPath('data.lines.0.fulfilment_note', null);

        $this->assertSame($this->south->id, $order->lines()->first()->warehouse_id);

        Sanctum::actingAs($this->southStaff);
        $this->getJson('/api/v1/order-preparations')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertOk()->assertJsonPath('data.readiness', 'ready');

        Sanctum::actingAs($this->rep);
        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])->assertOk();
        $this->assertSame(100, (int) InventoryBatch::query()->where('warehouse_id', $this->north->id)->sum('qty_cartons'), 'the short warehouse is untouched');
        $this->assertSame(95, (int) InventoryBatch::query()->where('warehouse_id', $this->south->id)->sum('qty_cartons'));
    }

    public function test_the_new_warehouse_is_told_an_item_was_moved_to_it(): void
    {
        $manager = $this->user('Warehouse Manager');
        $this->south->update(['manager_id' => $manager->id]);
        $order = $this->orderFor([$this->north]);
        $lineId = $order->lines()->value('id');
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/order-preparations/{$order->id}/lines/{$lineId}/reassign", ['warehouse_id' => $this->south->id])->assertOk();

        $this->assertDatabaseHas('notifications', ['user_id' => $manager->id, 'type' => 'order.reassigned', 'link_id' => $order->id]);
    }

    public function test_an_item_cannot_be_moved_to_a_warehouse_without_enough_stock(): void
    {
        $empty = Warehouse::factory()->recycle($this->tenant)->create();
        $order = $this->orderFor([$this->north]);
        $lineId = $order->lines()->value('id');
        Sanctum::actingAs($this->admin);

        $message = $this->postJson("/api/v1/order-preparations/{$order->id}/lines/{$lineId}/reassign", ['warehouse_id' => $empty->id])
            ->assertUnprocessable()->json('message');

        $this->assertMatchesRegularExpression('/^That warehouse does not have enough of this item: 0 (cartons|packs) available, [1-9]\d* (cartons|packs) needed\.$/', $message);

        $this->assertSame($this->north->id, $order->lines()->first()->warehouse_id);
    }

    public function test_only_those_who_may_reassign_can_move_an_item(): void
    {
        $order = $this->orderFor([$this->north]);
        $lineId = $order->lines()->value('id');

        foreach ([$this->northStaff, $this->rep, $this->user('Sales Manager'), $this->user('Warehouse Manager')] as $user) {
            Sanctum::actingAs($user);
            $this->postJson("/api/v1/order-preparations/{$order->id}/lines/{$lineId}/reassign", ['warehouse_id' => $this->south->id])->assertForbidden();
        }

        Sanctum::actingAs($this->user('Owner'));
        $this->postJson("/api/v1/order-preparations/{$order->id}/lines/{$lineId}/reassign", ['warehouse_id' => $this->south->id])->assertOk();
    }

    public function test_an_order_already_invoiced_cannot_be_prepared_or_moved(): void
    {
        $order = $this->orderFor([$this->north]);
        $lineId = $order->lines()->value('id');
        Sanctum::actingAs($this->northStaff);
        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertOk();
        Sanctum::actingAs($this->rep);
        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])->assertOk();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/order-preparations/{$order->id}/lines/{$lineId}/reassign", ['warehouse_id' => $this->south->id])
            ->assertUnprocessable()->assertJsonPath('message', 'This order has already been invoiced.');
        $this->postJson("/api/v1/order-preparations/{$order->id}/short", ['lines' => [['line_id' => $lineId]]])->assertUnprocessable();
    }

    public function test_changing_the_items_of_an_order_the_warehouse_prepared_sends_it_back_to_the_warehouse(): void
    {
        $order = $this->orderFor([$this->north]);
        Sanctum::actingAs($this->northStaff);
        $this->postJson("/api/v1/order-preparations/{$order->id}/ready")->assertOk();

        Sanctum::actingAs($this->rep);
        $this->putJson("/api/v1/sales-orders/{$order->id}", [
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->north->id, 'qty' => 8, 'unit' => 'Carton', 'unit_price' => 65]],
        ])->assertOk()->assertJsonPath('data.readiness', 'pending');

        $this->putJson("/api/v1/sales-orders/{$order->id}/status", ['status' => 'invoiced'])->assertUnprocessable();
    }

    public function test_a_counter_sale_needs_no_preparation(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-20',
            'payment_method_id' => $this->paymentMethodId($this->tenant),
            'lines' => [['product_id' => $this->product->id, 'warehouse_id' => $this->north->id, 'qty' => 3, 'unit' => 'Carton', 'unit_price' => 65]],
        ])->assertCreated();

        $this->assertSame(97, (int) InventoryBatch::query()->where('warehouse_id', $this->north->id)->sum('qty_cartons'));
    }

    private function user(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * An order the rep placed through the API, with one line of 5 cartons for each warehouse given.
     *
     * @param  array<int, Warehouse>  $warehouses
     */
    private function orderFor(array $warehouses): SalesOrder
    {
        Sanctum::actingAs($this->rep);

        $id = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id,
            'order_date' => '2026-12-20',
            'payment_method_id' => $this->paymentMethodId($this->tenant),
            'lines' => array_map(fn (Warehouse $warehouse) => [
                'product_id' => $this->product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65,
            ], $warehouses),
        ])->assertCreated()->json('data.id');

        return SalesOrder::query()->findOrFail($id);
    }
}
