<?php

namespace Modules\Accounting\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Http\Resources\AccountResource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Support\JournalReferenceRegistry;
use Modules\Accounting\Support\JournalReferenceType;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * Every journal entry says which document it came from: its type, its number, and the document itself in full
 * (as that document's own API resource). A ledger account stands in for a document here, since the type
 * registry is what is under test, not any one module's documents.
 */
class JournalEntryReferenceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Account $document;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->document = Account::factory()->recycle($this->tenant)->create(['code' => '1110', 'name' => 'Cash']);

        app('translator')->addLines(['accounting.sample_type' => 'Ledger account', 'accounting.sample_line' => 'Sample :number'], 'en');
        app('translator')->addLines(['accounting.sample_type' => 'حساب دفتر', 'accounting.sample_line' => 'عينة :number'], 'ar');
        app(JournalReferenceRegistry::class)->register(new JournalReferenceType(
            type: 'ledger_account',
            labelKey: 'accounting.sample_type',
            model: Account::class,
            resource: AccountResource::class,
            permission: 'chart-of-accounts.view',
            with: ['parent'],
            number: fn (Account $account): string => $account->code,
        ));
    }

    public function test_an_entry_returns_its_document_in_full_with_the_type_label_and_number(): void
    {
        $entry = $this->entry(['ref' => $this->document->id, 'ref_type' => 'ledger_account']);
        $this->actingAsRole('Accountant');

        $this->getJson("/api/v1/journal-entries/{$entry->id}")
            ->assertOk()
            ->assertJsonPath('data.reference.type', 'ledger_account')
            ->assertJsonPath('data.reference.type_label', 'Ledger account')
            ->assertJsonPath('data.reference.id', $this->document->id)
            ->assertJsonPath('data.reference.number', '1110')
            ->assertJsonPath('data.reference.document.id', $this->document->id)
            ->assertJsonPath('data.reference.document.name', 'Cash');
    }

    public function test_the_list_returns_each_entrys_document_and_the_type_label_in_the_language_asked_for(): void
    {
        $this->entry(['ref' => $this->document->id, 'ref_type' => 'ledger_account']);
        $this->actingAsRole('Accountant');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/journal-entries')
            ->assertOk()
            ->assertJsonPath('data.0.reference.type_label', 'حساب دفتر')
            ->assertJsonPath('data.0.reference.document.id', $this->document->id);
    }

    public function test_a_viewer_without_the_documents_permission_gets_no_document_but_still_sees_its_number(): void
    {
        $entry = $this->entry(['ref' => $this->document->id, 'ref_type' => 'ledger_account']);
        $viewer = User::factory()->recycle($this->tenant)->create();
        $viewer->givePermissionTo('journal-entries.view');
        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/journal-entries/{$entry->id}")
            ->assertOk()
            ->assertJsonPath('data.reference.type', 'ledger_account')
            ->assertJsonPath('data.reference.number', '1110')
            ->assertJsonPath('data.reference.document', null);
    }

    public function test_a_document_that_no_longer_exists_returns_its_type_and_no_document(): void
    {
        $entry = $this->entry(['ref' => (string) Str::ulid(), 'ref_type' => 'ledger_account']);
        $this->actingAsRole('Accountant');

        $this->getJson("/api/v1/journal-entries/{$entry->id}")
            ->assertOk()
            ->assertJsonPath('data.reference.type', 'ledger_account')
            ->assertJsonPath('data.reference.number', null)
            ->assertJsonPath('data.reference.document', null);
    }

    public function test_another_tenants_document_is_never_returned(): void
    {
        $foreign = Account::factory()->recycle(Tenant::factory()->create())->create(['code' => '9999']);
        $entry = $this->entry(['ref' => $foreign->id, 'ref_type' => 'ledger_account']);
        $this->actingAsRole('Accountant');

        $this->getJson("/api/v1/journal-entries/{$entry->id}")
            ->assertOk()
            ->assertJsonPath('data.reference.number', null)
            ->assertJsonPath('data.reference.document', null);
    }

    public function test_an_entry_without_a_reference_type_has_no_reference(): void
    {
        $entry = $this->entry(['ref' => 'MANUAL', 'type' => 'manual']);
        $this->actingAsRole('Accountant');

        $this->getJson("/api/v1/journal-entries/{$entry->id}")
            ->assertOk()
            ->assertJsonPath('data.reference', null);
    }

    public function test_the_description_is_returned_in_the_language_asked_for(): void
    {
        $entry = $this->entry([
            'ref' => $this->document->id, 'ref_type' => 'ledger_account', 'description' => 'Sample 1110',
            'description_key' => 'accounting.sample_line', 'description_params' => ['number' => '1110'],
        ]);
        $this->actingAsRole('Accountant');

        $this->getJson("/api/v1/journal-entries/{$entry->id}")->assertJsonPath('data.description', 'Sample 1110');
        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/journal-entries/{$entry->id}")->assertJsonPath('data.description', 'عينة 1110');
    }

    public function test_an_entry_without_a_key_keeps_its_stored_text_whatever_the_language(): void
    {
        $entry = $this->entry(['ref' => 'MANUAL', 'type' => 'manual', 'description' => 'Capital introduced']);
        $this->actingAsRole('Accountant');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/journal-entries/{$entry->id}")
            ->assertJsonPath('data.description', 'Capital introduced');
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_entries(): void
    {
        $this->actingAsRole('Accountant');
        $this->entries(2);
        $this->getJson('/api/v1/journal-entries')->assertOk();

        DB::enableQueryLog();
        $this->getJson('/api/v1/journal-entries')->assertOk()->assertJsonCount(2, 'data');
        $withTwo = count(DB::getQueryLog());

        $this->entries(13);
        DB::flushQueryLog();
        $this->getJson('/api/v1/journal-entries')->assertOk()->assertJsonCount(15, 'data');

        $this->assertSame($withTwo, count(DB::getQueryLog()));
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    private function entries(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->entry(['ref' => $this->document->id, 'ref_type' => 'ledger_account']);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(array $attributes): JournalEntry
    {
        return JournalEntry::create($attributes + [
            'tenant_id' => $this->tenant->id,
            'description' => 'Entry',
            'entry_date' => now(),
            'posted' => true,
        ]);
    }
}
