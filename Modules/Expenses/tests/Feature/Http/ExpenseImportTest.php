<?php

namespace Modules\Expenses\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Expenses\Models\Expense;
use Modules\Expenses\Models\ExpenseCategory;
use Tests\Concerns\BuildsWorkbooks;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class ExpenseImportTest extends TestCase
{
    use BuildsWorkbooks, EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
    }

    public function test_the_template_downloads_and_imports_back_as_it_is(): void
    {
        $this->actingAsRole('Administrator');
        $category = $this->category('Rent');

        $template = $this->get('/api/v1/expenses/import-template')->assertOk()->assertDownload('expenses-import-template.xlsx');

        $this->postJson('/api/v1/expenses/import', ['file' => $this->templateAsUpload($template)])->assertOk()->assertJsonPath('created', 1);

        $expense = Expense::query()->firstOrFail();
        $this->assertSame($category->id, $expense->category_id);
        $this->assertSame('approved', $expense->status);
        $this->assertSame('Bank Transfer', $expense->paymentMethod->name);
        $this->assertSame('5000.00', $expense->amount);
        $this->assertSame('Landlord', $expense->payee);
        $this->assertNotNull($expense->journal_entry_id);
    }

    public function test_an_approved_expense_is_on_the_books_on_its_own_date(): void
    {
        $this->actingAsRole('Administrator');
        $this->category('Rent');
        $csv = "Date,Description,Amount,Category,Payment Method\n2025-02-10,February rent,750,Rent,cash\n";

        $this->postJson('/api/v1/expenses/import', ['file' => UploadedFile::fake()->createWithContent('e.csv', $csv)])->assertOk();

        $this->assertSame('750.00', Account::query()->where('code', '6200')->firstOrFail()->balance);
        $this->assertSame('-750.00', Account::query()->where('code', '1110')->firstOrFail()->balance);
        $this->assertSame('2025-02-10', Expense::query()->firstOrFail()->journalEntry->entry_date->toDateString());
    }

    public function test_an_unknown_category_or_a_bad_amount_is_reported_by_row_and_nothing_is_imported(): void
    {
        $this->actingAsRole('Administrator');
        $this->category('Rent');
        $csv = "Date,Description,Amount,Category\n2025-02-10,Rent,750,Rent\n2025-02-11,Mystery,100,Nowhere\n2025-02-12,Free,0,Rent\n";

        $this->postJson('/api/v1/expenses/import', ['file' => UploadedFile::fake()->createWithContent('e.csv', $csv)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.row', 3)
            ->assertJsonPath('errors.0.errors.category.0', 'No expense category named "Nowhere".')
            ->assertJsonPath('errors.1.row', 4)
            ->assertJsonStructure(['errors' => [1 => ['errors' => ['amount']]]]);

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_the_same_expense_imported_twice_is_taken_once(): void
    {
        $this->actingAsRole('Administrator');
        $this->category('Rent');
        $csv = "Date,Description,Amount,Category\n2025-02-10,February rent,750,Rent\n";
        $file = fn () => UploadedFile::fake()->createWithContent('e.csv', $csv);

        $this->postJson('/api/v1/expenses/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 1);
        $this->postJson('/api/v1/expenses/import', ['file' => $file()])->assertOk()->assertJsonPath('created', 0)->assertJsonPath('skipped', 1);

        $this->assertSame(1, Expense::query()->count());
    }

    public function test_only_users_who_can_add_expenses_can_import_or_get_the_template(): void
    {
        $this->actingAsRole('Auditor');

        $this->getJson('/api/v1/expenses/import-template')->assertForbidden();
        $this->postJson('/api/v1/expenses/import', ['file' => UploadedFile::fake()->createWithContent('e.csv', "Date,Description,Amount,Category\n")])->assertForbidden();
    }

    private function category(string $name): ExpenseCategory
    {
        $account = Account::query()->where('tenant_id', $this->tenant->id)->where('code', '6200')->firstOrFail();

        return ExpenseCategory::factory()->recycle($this->tenant)->create(['name' => $name, 'account_id' => $account->id]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
