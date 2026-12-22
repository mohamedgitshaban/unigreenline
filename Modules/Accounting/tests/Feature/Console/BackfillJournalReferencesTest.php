<?php

namespace Modules\Accounting\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\Loan;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * Entries posted before journal entries kept a document type and a translatable wording are brought up to date:
 * the type is found by looking the entry's `ref` up among the registered kinds of document, the wording by
 * recognising the sentence that was written then. Whatever cannot be recognised is left as it was.
 */
class BackfillJournalReferencesTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $administrator = User::factory()->recycle($this->tenant)->create();
        $administrator->assignRole('Administrator');
        Sanctum::actingAs($administrator);
    }

    public function test_a_legacy_entry_gets_its_document_type_and_a_translatable_wording(): void
    {
        [$id, $number] = $this->legacyLoanEntry('Loan received %s Bank loan');

        $this->artisan('accounting:backfill-journal-references')->expectsOutputToContain('Updated 1 of 1')->assertSuccessful();

        $entry = JournalEntry::query()->where('ref', $id)->firstOrFail();
        $this->assertSame('loan', $entry->ref_type);
        $this->assertSame('accounting.journal.loan_received', $entry->description_key);
        $this->assertEquals(['number' => $number, 'name' => 'Bank loan'], $entry->description_params);
        $this->assertSame("Loan received {$number} Bank loan", $entry->description);
        $this->assertSame("قرض مستلم {$number} Bank loan", $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/journal-entries/{$entry->id}")->json('data.description'));
    }

    public function test_a_reversal_gets_its_wording_and_a_manual_entry_is_left_alone(): void
    {
        $manualId = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-10-01', 'description' => 'Capital introduced', 'ref' => 'CAP-1',
            'lines' => [
                ['account_id' => Account::query()->where('code', '1110')->value('id'), 'debit' => 500],
                ['account_id' => Account::query()->where('code', '3100')->value('id'), 'credit' => 500],
            ],
        ])->assertCreated()->json('data.id');
        $reversalId = $this->postJson("/api/v1/journal-entries/{$manualId}/reverse")->assertCreated()->json('data.id');
        DB::table('journal_entries')->where('id', $reversalId)->update(['description_key' => null, 'description_params' => null, 'description' => 'Reversal of: Capital introduced']);

        $this->artisan('accounting:backfill-journal-references')->expectsOutputToContain('Updated 1 of 1')->assertSuccessful();

        $reversal = JournalEntry::query()->findOrFail($reversalId);
        $this->assertSame('accounting.journal.reversal_of', $reversal->description_key);
        $this->assertSame(['description' => 'Capital introduced'], $reversal->description_params);
        $this->assertNull($reversal->ref_type);
        $manual = JournalEntry::query()->findOrFail($manualId);
        $this->assertNull($manual->description_key);
        $this->assertNull($manual->ref_type);
        $this->assertSame('Capital introduced', $manual->description);
    }

    public function test_an_entry_whose_wording_is_not_recognised_still_gets_its_type_and_keeps_its_text(): void
    {
        [$id] = $this->legacyLoanEntry('Hand edited note');

        $this->artisan('accounting:backfill-journal-references')->expectsOutputToContain('wording not recognised on 1')->assertSuccessful();

        $entry = JournalEntry::query()->where('ref', $id)->firstOrFail();
        $this->assertSame('loan', $entry->ref_type);
        $this->assertNull($entry->description_key);
        $this->assertSame('Hand edited note', $entry->description);
    }

    public function test_an_entry_without_a_ref_is_read_without_trouble(): void
    {
        foreach (['Reversal of: Capital introduced', 'Adjusted by hand'] as $description) {
            JournalEntry::query()->create(['tenant_id' => $this->tenant->id, 'ref' => null, 'type' => 'system', 'description' => $description, 'entry_date' => now(), 'posted' => true]);
        }

        $this->artisan('accounting:backfill-journal-references')->expectsOutputToContain('Updated 1 of 2')->assertSuccessful();

        $this->assertDatabaseHas('journal_entries', ['description' => 'Reversal of: Capital introduced', 'description_key' => 'accounting.journal.reversal_of']);
        $this->assertDatabaseHas('journal_entries', ['description' => 'Adjusted by hand', 'description_key' => null, 'ref_type' => null]);
    }

    public function test_a_dry_run_says_what_it_would_change_and_writes_nothing(): void
    {
        [$id] = $this->legacyLoanEntry('Loan received %s Bank loan');

        $this->artisan('accounting:backfill-journal-references', ['--dry-run' => true])->expectsOutputToContain('Would update 1 of 1')->assertSuccessful();

        $entry = JournalEntry::query()->where('ref', $id)->firstOrFail();
        $this->assertNull($entry->ref_type);
        $this->assertNull($entry->description_key);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->legacyLoanEntry('Loan received %s Bank loan');
        $this->artisan('accounting:backfill-journal-references')->assertSuccessful();
        $after = JournalEntry::query()->orderBy('id')->get(['id', 'ref_type', 'description', 'description_key', 'description_params'])->toArray();

        $this->artisan('accounting:backfill-journal-references')->expectsOutputToContain('Updated 0 of 0')->assertSuccessful();

        $this->assertSame($after, JournalEntry::query()->orderBy('id')->get(['id', 'ref_type', 'description', 'description_key', 'description_params'])->toArray());
    }

    /**
     * A loan taken and activated, its entry put back the way it was stored before references were typed.
     *
     * @param  string  $legacyText  The old sentence; a `%s` stands for the loan's number.
     * @return array{0: string, 1: string} The loan's id and number.
     */
    private function legacyLoanEntry(string $legacyText): array
    {
        $id = $this->postJson('/api/v1/loans', [
            'name' => 'Bank loan', 'principal' => 12000, 'annual_rate_pct' => 12, 'periods' => 12, 'start_date' => '2026-01-01', 'counterparty_name' => 'National Bank',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loans/{$id}/activate", ['account_code' => '1120'])->assertOk();
        $number = Loan::query()->findOrFail($id)->number;

        DB::table('journal_entries')->where('ref', $id)->update([
            'ref_type' => null, 'description_key' => null, 'description_params' => null, 'description' => sprintf($legacyText, $number),
        ]);

        return [$id, $number];
    }
}
