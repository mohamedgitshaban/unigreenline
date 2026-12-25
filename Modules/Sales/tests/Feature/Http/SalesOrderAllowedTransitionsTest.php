<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Tests\TestCase;

/**
 * An order says which statuses it can be moved to, so the form offers only those the server would accept: none to
 * someone who may not change the status, and no invoicing or delivery before the warehouse has every item ready.
 */
class SalesOrderAllowedTransitionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
    }

    public function test_each_status_lists_what_it_can_move_to(): void
    {
        $this->actingAsAdministrator();

        foreach ([
            'draft' => ['picking', 'invoiced', 'delivered', 'cancelled'],
            'picking' => ['invoiced', 'delivered', 'cancelled'],
            'invoiced' => ['delivered'],
            'delivered' => [],
            'cancelled' => [],
        ] as $status => $expected) {
            $order = $this->order($status);

            $this->getJson("/api/v1/sales-orders/{$order->id}")->assertOk()->assertJsonPath('data.allowed_transitions', $expected);
        }
    }

    public function test_an_order_the_warehouse_has_not_finished_with_cannot_be_invoiced_or_delivered_yet(): void
    {
        $this->actingAsAdministrator();
        $order = $this->order('draft', SalesOrderLine::FULFILMENT_PENDING);

        $this->getJson("/api/v1/sales-orders/{$order->id}")->assertOk()->assertJsonPath('data.allowed_transitions', ['picking', 'cancelled']);
    }

    public function test_someone_who_may_not_change_the_status_is_offered_nothing(): void
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->givePermissionTo('sales-orders.view');
        Sanctum::actingAs($user);
        $order = $this->order('draft');

        $this->getJson("/api/v1/sales-orders/{$order->id}")->assertOk()->assertJsonPath('data.allowed_transitions', []);
    }

    private function order(string $status, string $fulfilment = SalesOrderLine::FULFILMENT_READY): SalesOrder
    {
        $order = SalesOrder::factory()->recycle($this->tenant)->create(['status' => $status]);
        SalesOrderLine::factory()->recycle($this->tenant)->create(['so_id' => $order->id, 'fulfilment_status' => $fulfilment]);

        return $order;
    }

    private function actingAsAdministrator(): void
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }
}
