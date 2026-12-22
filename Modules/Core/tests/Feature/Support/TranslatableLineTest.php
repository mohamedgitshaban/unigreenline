<?php

namespace Modules\Core\Tests\Feature\Support;

use Modules\Core\Support\TranslatableLine;
use Tests\TestCase;

/**
 * The shared translator: a language key plus values, turned into words when they are read, in the reader's language.
 */
class TranslatableLineTest extends TestCase
{
    public function test_renders_a_line_with_its_values_in_the_requested_language(): void
    {
        $this->assertSame(
            'No chart-of-accounts entry found for code "1110".',
            TranslatableLine::render('accounting.errors.unknown_account_code', ['code' => '1110'], 'en'),
        );
        $this->assertSame(
            'لا يوجد حساب في دليل الحسابات بالرمز "1110".',
            TranslatableLine::render('accounting.errors.unknown_account_code', ['code' => '1110'], 'ar'),
        );
    }

    public function test_a_term_value_is_translated_into_the_requested_language(): void
    {
        $values = ['verb' => ['term' => 'core.change_verbs.updated']];

        $this->assertSame(['verb' => 'updated'], TranslatableLine::resolve($values, 'en'));
        $this->assertSame(['verb' => 'حدّث'], TranslatableLine::resolve($values, 'ar'));
    }

    public function test_a_term_that_is_missing_falls_back_to_its_default_or_else_its_key(): void
    {
        $values = [
            'with_default' => ['term' => 'core.no_such_line', 'default' => 'plain text'],
            'without_default' => ['term' => 'core.no_such_line'],
        ];

        $this->assertSame(
            ['with_default' => 'plain text', 'without_default' => 'core.no_such_line'],
            TranslatableLine::resolve($values, 'en'),
        );
    }

    public function test_a_list_is_joined_with_the_separator_of_the_language(): void
    {
        $values = ['fields' => ['list' => ['name', 'phone']]];

        $this->assertSame(['fields' => 'name, phone'], TranslatableLine::resolve($values, 'en'));
        $this->assertSame(['fields' => 'name، phone'], TranslatableLine::resolve($values, 'ar'));
    }

    public function test_plain_values_are_kept_as_they_are(): void
    {
        $this->assertSame(
            ['name' => 'Nile Farm', 'qty' => 5],
            TranslatableLine::resolve(['name' => 'Nile Farm', 'qty' => 5], 'ar'),
        );
    }
}
