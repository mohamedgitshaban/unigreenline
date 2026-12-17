<?php

namespace Modules\Accounting\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * An asset account of the chart can be marked as one money is received into (a till, a bank, a wallet). Those are
 * the accounts a collection can be paid into; the system's Cash and Bank accounts are marked from the start.
 */
class AccountPaymentFlagTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Accountant');
        Sanctum::actingAs($user);
    }

    public function test_the_systems_cash_and_bank_accounts_accept_payments_and_no_other_does(): void
    {
        $accepting = Account::query()->where('tenant_id', $this->tenant->id)->where('accepts_payments', true)->orderBy('code')->pluck('code')->all();

        $this->assertSame(['1110', '1120'], $accepting);
    }

    public function test_an_asset_account_can_be_created_as_accepting_payments(): void
    {
        $parent = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1100')->firstOrFail();

        $this->postJson('/api/v1/chart-of-accounts', ['code' => '1125', 'name' => 'CIB Bank', 'type' => 'Asset', 'parent_id' => $parent->id, 'accepts_payments' => true])
            ->assertCreated()
            ->assertJsonPath('data.accepts_payments', true);

        $this->postJson('/api/v1/chart-of-accounts', ['code' => '1126', 'name' => 'Petty box', 'type' => 'Asset', 'parent_id' => $parent->id])
            ->assertCreated()
            ->assertJsonPath('data.accepts_payments', false);
    }

    public function test_the_flag_can_be_switched_on_and_off(): void
    {
        $account = Account::factory()->recycle($this->tenant)->create(['code' => '1125', 'type' => 'Asset']);

        $this->putJson("/api/v1/chart-of-accounts/{$account->id}", ['accepts_payments' => true])->assertOk()->assertJsonPath('data.accepts_payments', true);
        $this->putJson("/api/v1/chart-of-accounts/{$account->id}", ['accepts_payments' => false])->assertOk()->assertJsonPath('data.accepts_payments', false);
    }

    public function test_only_an_asset_account_can_accept_payments(): void
    {
        $revenue = Account::factory()->recycle($this->tenant)->create(['code' => '4900', 'type' => 'Revenue']);
        $flagged = Account::factory()->recycle($this->tenant)->create(['code' => '1125', 'type' => 'Asset', 'accepts_payments' => true]);

        $this->putJson("/api/v1/chart-of-accounts/{$revenue->id}", ['accepts_payments' => true])->assertUnprocessable()->assertJsonValidationErrors('accepts_payments');
        $this->postJson('/api/v1/chart-of-accounts', ['code' => '4901', 'name' => 'Odd', 'type' => 'Revenue', 'accepts_payments' => true])->assertUnprocessable()->assertJsonValidationErrors('accepts_payments');
        $this->putJson("/api/v1/chart-of-accounts/{$flagged->id}", ['type' => 'Liability'])->assertUnprocessable()->assertJsonValidationErrors('accepts_payments');
    }

    public function test_the_cash_and_bank_accounts_cannot_be_switched_off_but_can_still_be_renamed(): void
    {
        $cash = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1110')->firstOrFail();

        $this->putJson("/api/v1/chart-of-accounts/{$cash->id}", ['accepts_payments' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accepts_payments');

        $this->putJson("/api/v1/chart-of-accounts/{$cash->id}", ['name' => 'Main till'])
            ->assertOk()
            ->assertJsonPath('data.accepts_payments', true);
    }

    public function test_a_system_account_other_than_cash_and_bank_cannot_accept_payments(): void
    {
        $receivable = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1200')->firstOrFail();

        $this->putJson("/api/v1/chart-of-accounts/{$receivable->id}", ['accepts_payments' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accepts_payments');
    }
}
