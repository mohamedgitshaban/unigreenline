<?php

namespace Modules\CRM\Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Tenant;
use Modules\CRM\Models\Customer;
use Tests\TestCase;

class MakeCustomerCreditLimitOptionalMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_still_on_the_old_default_limit_become_unlimited_and_agreed_limits_are_kept(): void
    {
        $tenant = Tenant::factory()->create();
        $neverAgreed = Customer::factory()->recycle($tenant)->create(['credit_limit' => 50000]);
        $agreed = Customer::factory()->recycle($tenant)->create(['credit_limit' => 80000]);

        $this->migration()->up();

        $this->assertNull($neverAgreed->fresh()->credit_limit);
        $this->assertSame('80000.00', $agreed->fresh()->credit_limit);
    }

    public function test_a_customer_inserted_without_a_credit_limit_has_none(): void
    {
        $tenant = Tenant::factory()->create();

        $customer = Customer::query()->create(['tenant_id' => $tenant->id, 'name' => 'Walk-in', 'type' => 'Other']);

        $this->assertNull($customer->fresh()->credit_limit);
        $this->assertNull(DB::table('customers')->where('id', $customer->id)->value('credit_limit'));
    }

    private function migration(): object
    {
        return require base_path('Modules/CRM/database/migrations/2026_12_17_090000_make_customer_credit_limit_optional.php');
    }
}
