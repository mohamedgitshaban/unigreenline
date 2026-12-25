<?php

namespace Modules\Analytics\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\TestCase;

/**
 * Which batches in stock are close to their expiry date or past it (GET /analytics/expiry).
 */
class ExpiryAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $main;

    private Product $tonic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo('2026-12-24 09:00:00');
        $this->tenant = Tenant::factory()->create();
        $this->main = Warehouse::factory()->recycle($this->tenant)->create();
        $this->tonic = Product::factory()->recycle($this->tenant)->create();

        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Owner');
        Sanctum::actingAs($user);
    }

    public function test_without_a_status_every_batch_in_stock_is_listed_soonest_expiry_first(): void
    {
        $this->batch('B-LATE', '2027-12-24');
        $this->batch('B-PAST', '2026-12-01');
        $this->batch('B-SOON', '2027-01-10');
        $this->batch('B-EMPTY', '2026-12-01', cartons: 0);
        InventoryBatch::factory()->create(['qty_cartons' => 5, 'exp_date' => '2026-12-02']);

        $response = $this->getJson('/api/v1/analytics/expiry')->assertOk();

        $this->assertSame(['B-PAST', 'B-SOON', 'B-LATE'], collect($response->json('data'))->pluck('batch_no')->all());
    }

    public function test_expiring_lists_batches_that_expire_within_ninety_days_and_not_those_already_expired(): void
    {
        $this->batch('B-EXPIRED', '2026-12-23');
        $this->batch('B-TODAY', '2026-12-24');
        $this->batch('B-DAY-90', '2027-03-24');
        $this->batch('B-DAY-91', '2027-03-25');

        $response = $this->getJson('/api/v1/analytics/expiry?status=expiring')->assertOk();

        $this->assertSame(['B-TODAY', 'B-DAY-90'], collect($response->json('data'))->pluck('batch_no')->all());
        $this->assertSame([0, 90], collect($response->json('data'))->pluck('days_left')->all());
    }

    public function test_the_expiring_window_can_be_changed_with_days(): void
    {
        $this->batch('B-DAY-30', '2027-01-23');
        $this->batch('B-DAY-31', '2027-01-24');

        $response = $this->getJson('/api/v1/analytics/expiry?status=expiring&days=30')->assertOk();

        $this->assertSame(['B-DAY-30'], collect($response->json('data'))->pluck('batch_no')->all());
    }

    public function test_expired_lists_only_batches_past_their_date_that_still_hold_stock(): void
    {
        $this->batch('B-EXPIRED', '2026-12-23');
        $this->batch('B-EXPIRED-EMPTY', '2026-12-01', cartons: 0);
        $this->batch('B-TODAY', '2026-12-24');

        $response = $this->getJson('/api/v1/analytics/expiry?status=expired')->assertOk();

        $this->assertSame(['B-EXPIRED'], collect($response->json('data'))->pluck('batch_no')->all());
        $response->assertJsonPath('data.0.days_left', -1);
    }

    public function test_a_warehouse_can_be_chosen(): void
    {
        $branch = Warehouse::factory()->recycle($this->tenant)->create();
        $this->batch('B-MAIN', '2027-01-10');
        $this->batch('B-BRANCH', '2027-01-10', warehouse: $branch);

        $response = $this->getJson("/api/v1/analytics/expiry?warehouse_id={$branch->id}")->assertOk();

        $this->assertSame(['B-BRANCH'], collect($response->json('data'))->pluck('batch_no')->all());
    }

    public function test_an_unknown_status_a_window_out_of_range_and_another_companys_warehouse_are_refused_with_422(): void
    {
        $foreign = Warehouse::factory()->create();

        $this->getJson('/api/v1/analytics/expiry?status=soon')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/v1/analytics/expiry?status=expiring&days=0')->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->getJson("/api/v1/analytics/expiry?warehouse_id={$foreign->id}")->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
    }

    private function batch(string $batchNo, string $expiresOn, int $cartons = 5, ?Warehouse $warehouse = null): InventoryBatch
    {
        return InventoryBatch::factory()->recycle([$this->tenant, $this->tonic])->for($warehouse ?? $this->main, 'warehouse')->create([
            'batch_no' => $batchNo, 'exp_date' => $expiresOn, 'qty_cartons' => $cartons,
        ]);
    }
}
