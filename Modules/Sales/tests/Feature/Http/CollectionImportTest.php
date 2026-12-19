<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalLine;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\BuildsWorkbooks;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class CollectionImportTest extends TestCase
{
    use BuildsWorkbooks, EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['code' => 'VP-32714', 'name' => 'Ahmed Vet', 'balance' => 4500]);
    }

    public function test_the_template_downloads_and_imports_back_as_it_is(): void
    {
        $this->actingAsRole('Administrator');
        $invoice = $this->invoice('SI-0111-112627', 1500);

        $template = $this->get('/api/v1/collections/import-template')->assertOk()->assertDownload('collections-import-template.xlsx');

        $this->postJson('/api/v1/collections/import', ['file' => $this->templateAsUpload($template)])->assertOk()->assertJsonPath('created', 1);

        $collection = Collection::query()->firstOrFail();
        $this->assertSame($invoice->id, $collection->invoice_id);
        $this->assertSame('1000.00', $collection->amount);
        $this->assertSame('Bank Transfer', $collection->paymentMethod->name);
        $this->assertSame('1120', $collection->account->code);
        $this->assertSame('CL-0113-1', $collection->reference);
        $this->assertSame('partial', $invoice->fresh()->status);
        $this->assertSame('500.00', $invoice->fresh()->balance);
        $this->assertSame('3500.00', $this->customer->fresh()->balance);
    }

    public function test_a_payment_pays_the_invoices_it_names_first_then_the_oldest_ones_and_is_dated_on_its_day(): void
    {
        $this->actingAsRole('Administrator');
        $oldest = $this->invoice('SI-1', 500, '2026-01-01');
        $named = $this->invoice('SI-2', 800, '2026-02-01');
        $csv = "Date,Customer Code,Amount,Method,Reference,Invoices\n2026-03-05,VP-32714,1000,Cash,CL-9,SI-2\n";

        $this->postJson('/api/v1/collections/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])->assertOk()->assertJsonPath('created', 1);

        $this->assertSame('paid', $named->fresh()->status);
        $this->assertSame('partial', $oldest->fresh()->status);
        $this->assertSame('300.00', $oldest->fresh()->balance);
        $this->assertEquals(['SI-1' => '200.00', 'SI-2' => '800.00'], Collection::query()->with('invoice')->get()->mapWithKeys(fn ($c) => [$c->invoice->number => $c->amount])->all());
        $cashEntry = JournalLine::query()->where('account_code', '1110')->firstOrFail()->journalEntry;
        $this->assertSame('2026-03-05', $cashEntry->entry_date->toDateString());
    }

    public function test_the_part_of_a_payment_with_no_invoice_left_is_booked_as_customer_credit_and_reported(): void
    {
        $this->actingAsRole('Administrator');
        $this->invoice('SI-1', 300);
        $csv = "Date,Customer Code,Amount,Method,Reference\n2026-03-05,VP-32714,1000,Bank Transfer,CL-9\n";
        $file = fn () => UploadedFile::fake()->createWithContent('c.csv', $csv);

        $this->postJson('/api/v1/collections/import', ['file' => $file()])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonCount(1, 'warnings');

        $this->assertSame('300.00', Collection::query()->firstOrFail()->amount);
        $credit = CustomerCredit::query()->firstOrFail();
        $this->assertSame('700.00', $credit->amount);
        $this->assertSame('Bank Transfer', $credit->paymentMethod->name);
        $this->assertSame('CL-9', $credit->reference);
        $this->assertSame('700.00', $this->customer->fresh()->credit_balance);
        $this->assertSame('700.00', Account::query()->where('code', '2500')->firstOrFail()->balance);
        $this->assertSame('1000.00', Account::query()->where('code', '1120')->firstOrFail()->balance);
        $this->getJson("/api/v1/customers/{$this->customer->id}")->assertOk()->assertJsonPath('data.credit_balance', '700.00');

        $this->postJson('/api/v1/collections/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 0)->assertJsonPath('skipped', 1);
        $this->assertSame(1, CustomerCredit::query()->count());
    }

    public function test_a_payment_from_a_customer_with_no_open_invoice_is_all_customer_credit(): void
    {
        $this->actingAsRole('Administrator');
        $csv = "Date,Customer Code,Amount,Method,Reference\n2026-03-05,VP-32714,250,Cash,CL-7\n";

        $this->postJson('/api/v1/collections/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $this->assertSame(0, Collection::query()->count());
        $this->assertSame('250.00', $this->customer->fresh()->credit_balance);
        $this->assertSame('250.00', Account::query()->where('code', '1110')->firstOrFail()->balance);
    }

    public function test_a_payment_already_imported_is_skipped(): void
    {
        $this->actingAsRole('Administrator');
        $this->invoice('SI-1', 1000);
        $csv = "Date,Customer Code,Amount,Method,Reference\n2026-03-05,VP-32714,400,Cash,CL-9\n";
        $file = fn () => UploadedFile::fake()->createWithContent('c.csv', $csv);

        $this->postJson('/api/v1/collections/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 1);
        $this->postJson('/api/v1/collections/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 0)->assertJsonPath('skipped', 1);

        $this->assertSame(1, Collection::query()->count());
        $this->assertSame('600.00', Invoice::query()->firstOrFail()->balance);
    }

    public function test_an_unknown_customer_or_a_name_shared_by_two_customers_is_reported_by_row(): void
    {
        $this->actingAsRole('Administrator');
        Customer::factory()->recycle($this->tenant)->create(['name' => 'Ahmed Vet']);
        $csv = "Date,Customer Code,Customer,Amount\n2026-03-05,ZZ-1,,100\n2026-03-05,,Ahmed Vet,100\n2026-03-05,,Nobody,100\n";

        $this->postJson('/api/v1/collections/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.errors.customer_code.0', 'No customer with code "ZZ-1".')
            ->assertJsonPath('errors.1.errors.customer.0', 'More than one customer is named "Ahmed Vet"; give the customer code.')
            ->assertJsonPath('errors.2.errors.customer.0', 'No customer named "Nobody".');

        $this->assertSame(0, Collection::query()->count());
    }

    public function test_only_users_who_can_add_collections_can_import_or_get_the_template(): void
    {
        $this->actingAsRole('Auditor');

        $this->getJson('/api/v1/collections/import-template')->assertForbidden();
        $this->postJson('/api/v1/collections/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', "Date,Amount\n")])->assertForbidden();
    }

    private function invoice(string $number, float $total, string $issued = '2026-01-01'): Invoice
    {
        $invoice = Invoice::factory()->recycle($this->tenant)->make([
            'customer_id' => $this->customer->id,
            'issued_date' => $issued,
            'subtotal' => $total,
            'tax_amount' => 0,
            'total' => $total,
            'balance' => $total,
        ]);
        $invoice->number = $number;
        $invoice->save();

        return $invoice;
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
