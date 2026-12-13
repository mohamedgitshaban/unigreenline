<?php

namespace Modules\CRM\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A customer pays Cash or on Credit (with the days he has to pay). Whatever way the terms are written — "cash only",
 * "نقدي", "Net 45" — they are stored as one of the two, because only the stored word decides how his sales are treated.
 */
class CustomerPaymentTermsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?int}>
     */
    public static function writtenTerms(): array
    {
        return [
            'plain cash' => ['Cash', 'Cash', null],
            'cash in lower case with a note' => ['cash only', 'Cash', null],
            'cash in arabic' => ['نقدي', 'Cash', null],
            'plain credit' => ['Credit', 'Credit', null],
            'the old word for credit' => ['Account', 'Credit', null],
            'credit in arabic' => ['آجل', 'Credit', null],
            'net days' => ['Net 45', 'Credit', 45],
            'days written out' => ['30 days', 'Credit', 30],
        ];
    }

    #[DataProvider('writtenTerms')]
    public function test_a_new_customers_terms_are_stored_as_cash_or_credit(string $written, string $stored, ?int $days): void
    {
        $this->postJson('/api/v1/customers', ['name' => 'Nile Clinic', 'type' => 'Clinic', 'pay_terms' => $written])
            ->assertCreated()
            ->assertJsonPath('data.pay_terms', $stored)
            ->assertJsonPath('data.credit_days', $days);
    }

    public function test_credit_days_given_on_their_own_win_over_the_days_in_the_words(): void
    {
        $this->postJson('/api/v1/customers', ['name' => 'Nile Clinic', 'type' => 'Clinic', 'pay_terms' => 'Net 45', 'credit_days' => 20])
            ->assertCreated()
            ->assertJsonPath('data.pay_terms', 'Credit')
            ->assertJsonPath('data.credit_days', 20);
    }

    #[DataProvider('unreadableTerms')]
    public function test_terms_that_are_neither_cash_nor_credit_are_refused(string $written): void
    {
        $this->postJson('/api/v1/customers', ['name' => 'Nile Clinic', 'type' => 'Clinic', 'pay_terms' => $written])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pay_terms' => 'Pay terms must be Cash or Credit.']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unreadableTerms(): array
    {
        return ['nonsense' => ['banana'], 'a word that only contains "day"' => ['Tuesday'], 'a word that only contains "net"' => ['Cabinet']];
    }

    public function test_changing_a_customers_terms_normalizes_them_too(): void
    {
        $customer = Customer::factory()->recycle($this->tenant)->create(['pay_terms' => 'Credit']);

        $this->putJson("/api/v1/customers/{$customer->id}", ['pay_terms' => 'نقدي'])
            ->assertOk()
            ->assertJsonPath('data.pay_terms', 'Cash');
    }

    public function test_the_import_reads_pay_terms_and_credit_days_and_names_the_rows_it_cannot_read(): void
    {
        $csv = "Name,Type,Pay Terms,Credit Days\n"
            ."Cash Clinic,Clinic,cash only,\n"
            ."Net Clinic,Clinic,Net 30,\n"
            ."Slow Clinic,Clinic,Credit,60\n"
            ."Odd Clinic,Clinic,banana,\n";

        $this->postJson('/api/v1/customers/import', ['file' => UploadedFile::fake()->createWithContent('customers.csv', $csv)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.row', 5);

        $this->assertDatabaseCount('customers', 0);

        $csv = str_replace("Odd Clinic,Clinic,banana,\n", '', $csv);

        $this->postJson('/api/v1/customers/import', ['file' => UploadedFile::fake()->createWithContent('customers.csv', $csv)])
            ->assertOk()
            ->assertJsonPath('created', 3);

        $this->assertDatabaseHas('customers', ['name' => 'Cash Clinic', 'pay_terms' => 'Cash', 'credit_days' => null]);
        $this->assertDatabaseHas('customers', ['name' => 'Net Clinic', 'pay_terms' => 'Credit', 'credit_days' => 30]);
        $this->assertDatabaseHas('customers', ['name' => 'Slow Clinic', 'pay_terms' => 'Credit', 'credit_days' => 60]);
    }

    public function test_the_import_template_has_the_payment_term_columns(): void
    {
        $this->get('/api/v1/customers/import-template')->assertOk()->assertDownload('customers-import-template.xlsx');
    }
}
