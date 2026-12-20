<?php

namespace Modules\Core\Tests\Feature\Lang;

use Tests\TestCase;

/**
 * Every module keeps its words in `Modules/X/lang`: English is what the code falls back to, Arabic must say the same
 * things. These checks catch a line that was added in one language only, a placeholder that got lost in translation,
 * and a key typed in the code that no language file has.
 */
class TranslationFilesTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $tree
     * @return array<string, string>
     */
    private function flatten(array $tree, string $prefix = ''): array
    {
        $lines = [];

        foreach ($tree as $key => $value) {
            is_array($value)
                ? $lines += $this->flatten($value, "{$prefix}{$key}.")
                : $lines["{$prefix}{$key}"] = (string) $value;
        }

        return $lines;
    }

    /**
     * Every line of every module for one language, keyed `group.key.path`. Validation files only carry field names
     * (and exist for Arabic alone), so they are left out.
     *
     * @return array<string, string>
     */
    private function lines(string $locale): array
    {
        $lines = [];

        foreach (glob(base_path("Modules/*/lang/{$locale}/*.php")) as $file) {
            $group = basename($file, '.php');

            if ($group !== 'validation') {
                $lines += $this->flatten([$group => require $file]);
            }
        }

        return $lines;
    }

    /**
     * @return array<int, string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/:[A-Za-z_]+/', $text, $found);
        $names = array_map('strtolower', array_unique($found[0]));
        sort($names);

        return $names;
    }

    /**
     * @return array<int, string>
     */
    private function phpFiles(): array
    {
        return array_merge(
            glob(base_path('Modules/*/app/*/*.php')),
            glob(base_path('Modules/*/app/*/*/*.php')),
            glob(base_path('Modules/*/app/*/*/*/*.php')),
        );
    }

    public function test_every_english_line_has_an_arabic_one_and_the_other_way_round(): void
    {
        $english = $this->lines('en');
        $arabic = $this->lines('ar');

        $this->assertSame([], array_values(array_diff(array_keys($english), array_keys($arabic))), 'English lines with no Arabic line');
        $this->assertSame([], array_values(array_diff(array_keys($arabic), array_keys($english))), 'Arabic lines with no English line');
        $this->assertNotEmpty($english);
    }

    public function test_an_arabic_line_is_never_empty_and_keeps_the_placeholders_of_the_english_one(): void
    {
        $arabic = $this->lines('ar');
        $mismatched = [];

        foreach ($this->lines('en') as $key => $text) {
            if (! isset($arabic[$key])) {
                continue;
            }

            if (trim($arabic[$key]) === '' && trim($text) !== '') {
                $mismatched[] = "{$key} is empty";
            } elseif ($this->placeholders($text) !== $this->placeholders($arabic[$key])) {
                $mismatched[] = "{$key}: ".implode(' ', $this->placeholders($text)).' vs '.implode(' ', $this->placeholders($arabic[$key]));
            }
        }

        $this->assertSame([], $mismatched);
    }

    public function test_a_group_name_belongs_to_one_module(): void
    {
        $owners = [];

        foreach (glob(base_path('Modules/*/lang/en/*.php')) as $file) {
            $owners[basename($file, '.php')][] = basename(dirname($file, 3));
        }

        $shared = array_filter($owners, fn (array $modules) => count($modules) > 1);

        $this->assertSame([], $shared, 'Module language groups are merged into one namespace, so two modules cannot share a file name');
    }

    public function test_every_key_the_code_asks_for_exists(): void
    {
        $known = $this->lines('en');
        $groups = array_unique(array_map(fn (string $key) => explode('.', $key)[0], array_keys($known)));
        $pattern = '/(?:__\(|Lang::(?:get|has)\(|\'term\' => )\s*[\'"]((?:'.implode('|', $groups).')\.[a-z0-9_.]+)[\'"]/';
        $missing = [];

        foreach ($this->phpFiles() as $file) {
            preg_match_all($pattern, file_get_contents($file), $found);

            foreach ($found[1] as $key) {
                if (! isset($known[$key]) && ! str_ends_with($key, '.')) {
                    $missing[] = $key.' ('.str_replace(base_path().'/', '', $file).')';
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }

    public function test_the_arabic_json_files_agree_with_each_other_and_say_something(): void
    {
        $seen = [];

        foreach (array_merge(glob(base_path('Modules/*/lang/ar.json')), [base_path('lang/ar.json')]) as $file) {
            foreach (json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) as $english => $arabic) {
                $this->assertNotSame('', trim($arabic), "{$english} has no Arabic text in {$file}");
                $this->assertSame($seen[$english] ?? $arabic, $arabic, "Two files translate '{$english}' differently");
                $seen[$english] = $arabic;
            }
        }

        $this->assertNotEmpty($seen);
    }

    public function test_every_word_a_dashboard_shows_has_an_arabic_translation(): void
    {
        $translated = [];

        foreach (array_merge(glob(base_path('Modules/*/lang/ar.json')), [base_path('lang/ar.json')]) as $file) {
            $translated += json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        }

        $string = "((?:\\\\\\\\.|[^'\\\\\\\\])*)";
        $patterns = [
            "/Widgets::(?:kpi|chart|table)\\(\\s*'[^']*',\\s*'{$string}'/",
            "/\\['key' => '[^']*', 'label' => '{$string}'/",
            "/function label\\(\\): string\\s*\\{\\s*return '{$string}';/",
            "/new Dashboard\\('[^']*', '{$string}', '[^']*', '{$string}'\\)/",
        ];
        $missing = [];

        $dashboardFiles = array_filter($this->phpFiles(), fn (string $file) => str_contains($file, '/Dashboards/') || str_contains($file, '/Providers/'));

        foreach ($dashboardFiles as $file) {
            $source = file_get_contents($file);

            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $source, $found);

                foreach (array_slice($found, 1) as $words) {
                    foreach ($words as $word) {
                        $word = stripslashes($word);

                        if ($word !== '' && ! isset($translated[$word])) {
                            $missing[] = $word.' ('.basename($file).')';
                        }
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }
}
