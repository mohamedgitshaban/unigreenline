<?php

namespace Modules\Sales\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Tenant;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class ReconcileReceivablesTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
        $this->ensureLedgerAccounts($this->tenant);
        $customer = Customer::factory()->recycle($this->tenant)->create();
        $this->invoice = Invoice::factory()->recycle([$this->tenant, $customer])->create(['total' => 1000, 'paid' => 400, 'balance' => 600, 'status' => 'partial', 'payment_method_id' => null, 'number' => 'INV-000001']);

        // The invoice posted 1,000 and a collection took 400 back, which is what the 600 owed says.
        $journal = app(JournalPostingService::class);
        $journal->post($this->tenant->id, $this->invoice->id, 'Invoice issued', [['account_code' => '1200', 'debit' => 1000], ['account_code' => '4100', 'credit' => 1000]]);
        $collection = Collection::factory()->recycle([$this->tenant, $customer])->create(['invoice_id' => $this->invoice->id, 'amount' => 400]);
        $journal->post($this->tenant->id, $collection->id, 'Collection received', [['account_code' => '1110', 'debit' => 400], ['account_code' => '1200', 'credit' => 400]]);
    }

    public function test_when_the_ledger_and_the_invoices_agree_it_says_so(): void
    {
        $this->artisan('receivables:reconcile')
            ->expectsOutputToContain('Every posting on 1200 is explained by its invoice.')
            ->assertSuccessful();
    }

    public function test_it_finds_a_posting_no_document_explains_and_changes_nothing(): void
    {
        app(JournalPostingService::class)->post($this->tenant->id, 'MANUAL-2000', 'Manual receivable', [['account_code' => '1200', 'debit' => 2000], ['account_code' => '4100', 'credit' => 2000]]);

        $this->assertSame(0, Artisan::call('receivables:reconcile'));
        $output = Artisan::output();

        $this->assertStringContainsString('Postings on 1200 that no invoice, collection or return explains', $output);
        // The posting itself is shown: which entry, what it says and for how much.
        $this->assertMatchesRegularExpression('/MANUAL-2000\s*\|.*Manual receivable\s*\|\s*2000\.00\s*\|\s*0\.00/', $output);
        $this->assertStringContainsString('Nothing was changed.', $output);

        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertSame('600.00', $this->invoice->fresh()->balance);
    }

    public function test_it_names_the_invoice_whose_balance_the_ledger_does_not_back(): void
    {
        $this->invoice->forceFill(['balance' => 500])->save();

        $this->assertSame(0, Artisan::call('receivables:reconcile'));
        $output = Artisan::output();

        $this->assertStringContainsString('Invoices whose ledger share differs from what they say is owed', $output);
        $this->assertStringContainsString('Postings on 1200 for INV-000001', $output);
        // Its two postings are listed, so the entry that leaves the ledger different can be found.
        $this->assertMatchesRegularExpression('/Invoice issued\s*\|\s*1000\.00\s*\|\s*0\.00/', $output);
        $this->assertMatchesRegularExpression('/Collection received\s*\|\s*0\.00\s*\|\s*400\.00/', $output);
    }
}
