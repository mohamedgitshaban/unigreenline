<?php

namespace Modules\Accounting\Tests\Feature\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Database\Seeders\AccountSeeder;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Tenant;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class AccountFactoryTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    public function test_factory_accounts_never_take_a_code_the_system_accounts_use(): void
    {
        $tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($tenant);

        // A random 4-digit code would have hit one of the system accounts about once in 230 tries.
        Account::factory()->recycle($tenant)->count(300)->create();

        $systemCodes = array_column(AccountSeeder::ACCOUNTS, 'code');
        $factoryCodes = Account::query()->where('tenant_id', $tenant->id)->whereNotIn('code', $systemCodes)->pluck('code');

        $this->assertCount(300, $factoryCodes);
        $this->assertCount(300, $factoryCodes->unique());
    }
}
