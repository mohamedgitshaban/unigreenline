<?php

namespace Modules\Accounting\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Database\Seeders\AccountSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Sales\Models\Collection;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A payment method is how money is paid or received and the chart account it moves through. Every payment form reads
 * the same list of them, and none can exist without an account.
 */
class PaymentMethodTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
    }

    public function test_a_new_company_starts_with_cash_bank_transfer_cheque_credit_card_and_other_on_its_cash_and_bank_accounts(): void
    {
        $other = Tenant::factory()->create();
        (new AccountSeeder)->seedTenant($other);

        $methods = PaymentMethod::query()->where('tenant_id', $other->id)->with('account')->orderBy('name')->get();

        $this->assertSame(['Bank Transfer' => '1120', 'Cash' => '1110', 'Cheque' => '1120', 'Credit Card' => '1120', 'Other' => '1120'], $methods->pluck('account.code', 'name')->all());
        $this->assertSame('cash', $methods->firstWhere('name', 'Cash')->kind);
        $this->assertTrue($methods->every->active);
    }

    public function test_seeding_the_defaults_again_changes_nothing(): void
    {
        PaymentMethods::seedDefaults($this->tenant->id);

        $this->assertSame(5, PaymentMethod::query()->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_an_accountant_creates_a_method_tied_to_an_asset_account(): void
    {
        $this->actingAsRole('Accountant');
        $till = Account::factory()->recycle($this->tenant)->create(['code' => '1115', 'name' => 'Front till', 'type' => 'Asset']);

        $this->postJson('/api/v1/payment-methods', ['name' => 'Front till', 'kind' => 'cash', 'account_id' => $till->id])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Front till')
            ->assertJsonPath('data.kind', 'cash')
            ->assertJsonPath('data.is_cash', true)
            ->assertJsonPath('data.account.code', '1115');

        $this->assertDatabaseHas('payment_methods', ['tenant_id' => $this->tenant->id, 'name' => 'Front till', 'account_id' => $till->id]);
    }

    public function test_a_method_needs_a_name_a_kind_and_a_payable_asset_account(): void
    {
        $this->actingAsRole('Accountant');
        $revenue = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '4100')->firstOrFail();
        $receivable = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1200')->firstOrFail();
        $inactive = Account::factory()->recycle($this->tenant)->create(['type' => 'Asset', 'active' => false]);
        $foreign = Account::factory()->create(['type' => 'Asset']);

        $this->postJson('/api/v1/payment-methods', [])->assertJsonValidationErrors(['name', 'kind', 'account_id']);

        foreach ([$revenue, $receivable, $inactive, $foreign] as $account) {
            $this->postJson('/api/v1/payment-methods', ['name' => 'Wallet', 'kind' => 'other', 'account_id' => $account->id])
                ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        }

        $this->postJson('/api/v1/payment-methods', ['name' => 'Cash', 'kind' => 'cash', 'account_id' => $this->accountId('1110')])->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/payment-methods', ['name' => 'Wallet', 'kind' => 'bitcoin', 'account_id' => $this->accountId('1110')])->assertJsonValidationErrors('kind');
    }

    public function test_the_list_shows_every_method_with_its_account_and_can_be_filtered(): void
    {
        $this->actingAsRole('Accountant');
        PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Other')->update(['active' => false]);
        PaymentMethod::factory()->create();

        $this->getJson('/api/v1/payment-methods')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonFragment(['name' => 'Cash', 'kind' => 'cash']);

        $this->getJson('/api/v1/payment-methods?filter[active]=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Other');
        $this->getJson('/api/v1/payment-methods?filter[kind]=cheque')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.account.code', '1120');
    }

    public function test_a_method_can_be_renamed_repointed_and_retired(): void
    {
        $this->actingAsRole('Accountant');
        $cheque = PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Cheque')->firstOrFail();
        $till = Account::factory()->recycle($this->tenant)->create(['type' => 'Asset']);

        $this->putJson("/api/v1/payment-methods/{$cheque->id}", ['name' => 'Post-dated cheque', 'account_id' => $till->id, 'active' => false])
            ->assertOk()
            ->assertJsonPath('data.name', 'Post-dated cheque')
            ->assertJsonPath('data.account.id', $till->id)
            ->assertJsonPath('data.active', false);
    }

    public function test_the_last_active_cash_method_cannot_be_retired_or_changed_to_another_kind(): void
    {
        $this->actingAsRole('Accountant');
        $cash = PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Cash')->firstOrFail();

        $this->putJson("/api/v1/payment-methods/{$cash->id}", ['active' => false])->assertUnprocessable()->assertJsonValidationErrors('kind');
        $this->putJson("/api/v1/payment-methods/{$cash->id}", ['kind' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('kind');

        $till = PaymentMethod::factory()->cash()->recycle($this->tenant)->create(['tenant_id' => $this->tenant->id]);
        $this->putJson("/api/v1/payment-methods/{$cash->id}", ['active' => false])->assertOk();
        $this->assertSame($till->id, PaymentMethods::default($this->tenant->id)->id);
    }

    public function test_a_method_that_was_used_cannot_be_deleted_but_an_unused_one_can(): void
    {
        $this->actingAsRole('Administrator');
        $used = PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Cash')->firstOrFail();
        Collection::factory()->recycle($this->tenant)->create(['payment_method_id' => $used->id]);
        $unused = PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Credit Card')->firstOrFail();

        $this->deleteJson("/api/v1/payment-methods/{$used->id}")->assertConflict();
        $this->deleteJson("/api/v1/payment-methods/{$unused->id}")->assertNoContent();
        $this->assertDatabaseMissing('payment_methods', ['id' => $unused->id]);
    }

    public function test_another_companys_method_is_not_found_and_a_role_without_the_permission_is_refused(): void
    {
        $this->actingAsRole('Administrator');
        $foreign = PaymentMethod::factory()->create();

        $this->getJson("/api/v1/payment-methods/{$foreign->id}")->assertNotFound();
        $this->putJson("/api/v1/payment-methods/{$foreign->id}", ['active' => false])->assertNotFound();
        $this->deleteJson("/api/v1/payment-methods/{$foreign->id}")->assertNotFound();

        $this->actingAsRole('Sales Rep');
        $this->getJson('/api/v1/payment-methods')->assertForbidden();
        $this->postJson('/api/v1/payment-methods', ['name' => 'Wallet', 'kind' => 'other', 'account_id' => $this->accountId('1110')])->assertForbidden();
    }

    public function test_an_account_a_method_pays_through_cannot_be_retired_or_retyped(): void
    {
        $this->actingAsRole('Accountant');
        $till = Account::factory()->recycle($this->tenant)->create(['type' => 'Asset']);
        PaymentMethod::factory()->recycle($this->tenant)->create(['tenant_id' => $this->tenant->id, 'account_id' => $till->id]);

        $this->putJson("/api/v1/chart-of-accounts/{$till->id}", ['active' => false])->assertUnprocessable()->assertJsonValidationErrors('active');
        $this->putJson("/api/v1/chart-of-accounts/{$till->id}", ['type' => 'Liability'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->putJson("/api/v1/chart-of-accounts/{$till->id}", ['name' => 'Renamed till'])->assertOk();
    }

    public function test_a_payment_with_no_method_named_goes_to_the_cash_method_and_a_retired_method_is_not_found_by_name(): void
    {
        $this->assertSame('Cash', PaymentMethods::default($this->tenant->id)->name);
        $this->assertSame('1120', PaymentMethods::resolve($this->tenant->id, PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Cheque')->value('id'))->account->code);

        $this->assertSame('Bank Transfer', PaymentMethods::named($this->tenant->id, 'bank')->name);
        $this->assertSame('Cash', PaymentMethods::named($this->tenant->id, ' CASH ')->name);
        $this->assertNull(PaymentMethods::named($this->tenant->id, 'Bitcoin'));

        PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Cheque')->update(['active' => false]);
        $this->assertNull(PaymentMethods::named($this->tenant->id, 'Cheque'));
    }

    private function accountId(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->value('id');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
