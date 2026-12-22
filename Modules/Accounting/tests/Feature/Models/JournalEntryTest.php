<?php

namespace Modules\Accounting\Tests\Feature\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Core\Models\Tenant;
use Tests\TestCase;

/**
 * An entry keeps its words as a language key and values, so they can be read in the language of the reader.
 */
class JournalEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_description_is_read_in_the_language_of_the_reader(): void
    {
        app('translator')->addLines(['accounting.sample_label' => 'Sample :number'], 'en');
        app('translator')->addLines(['accounting.sample_label' => 'عينة :number'], 'ar');
        $entry = $this->entry(['description' => 'Sample INV-7', 'description_key' => 'accounting.sample_label', 'description_params' => ['number' => 'INV-7']]);

        $this->assertSame('Sample INV-7', $entry->localizedDescription());

        app()->setLocale('ar');

        $this->assertSame('عينة INV-7', $entry->localizedDescription());
    }

    public function test_an_entry_without_a_key_keeps_its_stored_text_in_every_language(): void
    {
        $entry = $this->entry(['description' => 'Capital introduced']);

        app()->setLocale('ar');

        $this->assertSame('Capital introduced', $entry->localizedDescription());
    }

    public function test_a_key_whose_line_is_missing_falls_back_to_the_stored_text(): void
    {
        $entry = $this->entry(['description' => 'Old wording', 'description_key' => 'accounting.no_such_line', 'description_params' => []]);

        app()->setLocale('ar');

        $this->assertSame('Old wording', $entry->localizedDescription());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(array $attributes): JournalEntry
    {
        return JournalEntry::create($attributes + [
            'tenant_id' => Tenant::factory()->create()->id,
            'ref' => 'x',
            'entry_date' => now(),
            'posted' => true,
        ]);
    }
}
