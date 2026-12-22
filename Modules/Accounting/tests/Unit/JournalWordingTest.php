<?php

namespace Modules\Accounting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The words of the ledger, checked as a whole: every posting site names a line that exists, both languages have
 * every line with the same values to fill in, and no line is left that nothing posts. Sites with no test of their
 * own (a scrapped batch, an early payoff...) are covered by this.
 */
class JournalWordingTest extends TestCase
{
    public function test_arabic_has_every_line_english_has_with_the_same_values_to_fill_in(): void
    {
        $english = require dirname(__DIR__, 2).'/lang/en/accounting.php';
        $arabic = require dirname(__DIR__, 2).'/lang/ar/accounting.php';

        foreach (['journal', 'journal_types'] as $group) {
            $this->assertEqualsCanonicalizing(array_keys($english[$group]), array_keys($arabic[$group]), "Lines of {$group} differ between English and Arabic.");

            foreach ($english[$group] as $key => $line) {
                $this->assertSame($this->placeholders($line), $this->placeholders($arabic[$group][$key]), "{$group}.{$key} asks for different values in Arabic.");
            }
        }
    }

    public function test_every_line_the_code_posts_with_is_defined(): void
    {
        $defined = array_keys((require dirname(__DIR__, 2).'/lang/en/accounting.php')['journal']);
        $used = [];

        foreach ($this->sourceFiles() as $path => $source) {
            preg_match_all("/accounting\.journal\.([a-z_]+)'/", $source, $matches);

            foreach ($matches[1] as $key) {
                $used[$key][] = $path;
            }
        }

        $this->assertNotEmpty($used);
        $this->assertSame([], array_values(array_diff(array_keys($used), $defined)), 'A posting site names a ledger line that is not defined.');
    }

    public function test_every_line_is_used_by_some_posting_site(): void
    {
        $defined = array_keys((require dirname(__DIR__, 2).'/lang/en/accounting.php')['journal']);
        $sources = array_filter($this->sourceFiles(), fn (string $path) => ! str_ends_with($path, 'LegacyJournalDescriptions.php'), ARRAY_FILTER_USE_KEY);
        $unused = array_filter($defined, function (string $key) use ($sources) {
            foreach ($sources as $source) {
                if (str_contains($source, "'{$key}'") || str_contains($source, "accounting.journal.{$key}")) {
                    return false;
                }
            }

            return true;
        });

        $this->assertSame([], array_values($unused), 'A ledger line is defined that nothing posts.');
    }

    /**
     * @return array<int, string>
     */
    private function placeholders(string $line): array
    {
        preg_match_all('/:([a-z_]+)/', $line, $matches);
        $names = array_unique($matches[1]);
        sort($names);

        return $names;
    }

    /**
     * @return array<string, string> The source of every file under Modules/*\/app, by path.
     */
    private function sourceFiles(): array
    {
        $files = [];

        foreach (glob(dirname(__DIR__, 3).'/*/app', GLOB_ONLYDIR) as $app) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $files;
    }
}
