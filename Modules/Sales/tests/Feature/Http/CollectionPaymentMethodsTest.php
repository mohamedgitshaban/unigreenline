<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A collection is paid into one of the chart's asset accounts that accept payments (a till, a bank, a wallet). The
 * form lists them at GET /collections/payment-methods and the money is booked to the one chosen; with none chosen,
 * Cash goes to the Cash account and every other method to the Bank account, as before.
 */
class CollectionPaymentMethodsTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 0]);
        $this->bank = $this->account('1125', 'CIB Bank', ['accepts_payments' => true]);
        $this->actingAsRole('Accountant');
    }

    public function test_the_choices_are_the_active_asset_accounts_of_the_chart_that_accept_payments(): void
    {
        $this->account('1130', 'Vodafone Cash', ['accepts_payments' => true, 'active' => false]);
        $this->account('1140', 'Petty box');
        Account::factory()->create(['code' => '1150', 'name' => 'Someone else', 'type' => 'Asset', 'accepts_payments' => true]);

        $response = $this->getJson('/api/v1/collections/payment-methods')->assertOk();

        $this->assertSame(['1110', '1120', '1125'], array_column($response->json('data'), 'code'));
        $this->assertSame(['Cash', 'Bank', 'CIB Bank'], array_column($response->json('data'), 'name'));
        $this->assertSame([true, false, false], array_column($response->json('data'), 'default'));
        $this->assertSame(['Cash', 'Bank Transfer', 'Bank Transfer'], array_column($response->json('data'), 'method'));
        $this->assertSame($this->bank->id, $response->json('data.2.id'));
        $this->assertSame(['Cash', 'Bank Transfer', 'Cheque', 'Credit Card', 'Other'], $response->json('methods'));
    }

    public function test_collecting_into_an_account_books_the_money_there_and_names_the_account(): void
    {
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 100, 'account_id' => $this->bank->id])
            ->assertCreated()
            ->assertJsonPath('data.account.id', $this->bank->id)
            ->assertJsonPath('data.account.code', '1125')
            ->assertJsonPath('data.account.name', 'CIB Bank')
            ->assertJsonPath('data.method', 'Bank Transfer');

        $this->assertEquals(100, $this->bank->fresh()->balance);
        $this->assertEquals(0, $this->balanceOf('1120'));
        $this->assertEquals(0, $this->balanceOf('1110'));
    }

    public function test_a_method_given_with_the_account_is_kept(): void
    {
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 50, 'method' => 'Cheque', 'account_id' => $this->bank->id])
            ->assertCreated()
            ->assertJsonPath('data.method', 'Cheque')
            ->assertJsonPath('data.account.code', '1125');
    }

    public function test_without_an_account_cash_goes_to_the_cash_account_and_any_other_method_to_the_bank(): void
    {
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 30])->assertCreated()->assertJsonPath('data.account.code', '1110');
        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 20, 'method' => 'Cheque'])->assertCreated()->assertJsonPath('data.account.code', '1120');

        $this->assertEquals(30, $this->balanceOf('1110'));
        $this->assertEquals(20, $this->balanceOf('1120'));
    }

    public function test_an_account_that_cannot_take_payments_is_refused(): void
    {
        $invoice = $this->invoice();
        $notFlagged = $this->account('1140', 'Petty box');
        $inactive = $this->account('1130', 'Old wallet', ['accepts_payments' => true, 'active' => false]);
        $foreign = Account::factory()->create(['code' => '1150', 'type' => 'Asset', 'accepts_payments' => true]);
        $receivable = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '1200')->firstOrFail();

        foreach ([$notFlagged, $inactive, $foreign, $receivable] as $account) {
            $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 10, 'account_id' => $account->id])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('account_id');
        }

        $this->assertDatabaseCount('collections', 0);
    }

    public function test_a_collection_can_name_just_the_account_and_the_method_follows_from_it(): void
    {
        $invoice = $this->invoice();

        $this->postJson('/api/v1/collections', ['invoice_id' => $invoice->id, 'amount' => 40, 'account_id' => $this->bank->id])
            ->assertCreated()
            ->assertJsonPath('data.method', 'Bank Transfer')
            ->assertJsonPath('data.account.code', '1125');

        $this->postJson('/api/v1/collections', ['invoice_id' => $invoice->id, 'amount' => 40])->assertUnprocessable()->assertJsonValidationErrors('method');
    }

    public function test_a_payment_from_the_customer_is_booked_to_the_account_for_every_invoice_it_settles(): void
    {
        $this->invoice(['due_date' => '2026-01-01']);
        $this->invoice(['due_date' => '2026-02-01']);

        $response = $this->postJson("/api/v1/customers/{$this->customer->id}/collections", ['amount' => 1500, 'method' => 'Bank Transfer', 'account_id' => $this->bank->id])->assertCreated();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame([$this->bank->id, $this->bank->id], array_column(array_column($response->json('data'), 'account'), 'id'));
        $this->assertEquals(1500, $this->bank->fresh()->balance);
    }

    public function test_it_needs_the_permission_to_view_collections_and_a_login(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/collections/payment-methods')->assertUnauthorized();

        $this->actingAsRole('Warehouse Employee');

        $this->getJson('/api/v1/collections/payment-methods')->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function account(string $code, string $name, array $attributes = []): Account
    {
        return Account::factory()->recycle($this->tenant)->create($attributes + ['code' => $code, 'name' => $name, 'type' => 'Asset', 'level' => 3]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->recycle([$this->tenant, $this->customer])->create($attributes + ['subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000, 'balance' => 1000]);
    }

    private function balanceOf(string $code): float
    {
        return (float) Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->value('balance');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
