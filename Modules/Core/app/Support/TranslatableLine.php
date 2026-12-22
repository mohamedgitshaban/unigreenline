<?php

namespace Modules\Core\Support;

use Illuminate\Support\Facades\Lang;

/**
 * Turns a language key and its values into words when they are read, in the language of the reader. What is
 * stored is the key and the values; what is shown is chosen then. A value is plain data (a name, a number, a
 * date: kept as it is), or a word to translate:
 *
 *     ['term' => 'core.change_verbs.updated']                         one language line
 *     ['term' => 'x.y', 'params' => [...], 'default' => 'text']      a line with its own placeholders, and what to show if it is missing
 *     ['attribute' => 'unit_price']                                   a field name, as validation messages call it
 *     ['list' => [...]]                                               several of the above, joined
 *
 * Notifications and journal entries both keep their text this way.
 */
final class TranslatableLine
{
    /**
     * @param  array<string, mixed>  $params
     */
    public static function render(string $key, array $params, string $locale): string
    {
        return Lang::get($key, self::resolve($params, $locale), $locale);
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array<array-key, mixed>
     */
    public static function resolve(array $params, string $locale): array
    {
        return array_map(fn (mixed $value) => self::resolveValue($value, $locale), $params);
    }

    private static function resolveValue(mixed $value, string $locale): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (isset($value['term'])) {
            if (! Lang::has($value['term'], $locale)) {
                return $value['default'] ?? $value['term'];
            }

            return Lang::get($value['term'], self::resolve($value['params'] ?? [], $locale), $locale);
        }

        if (isset($value['attribute'])) {
            $key = "validation.attributes.{$value['attribute']}";

            return Lang::has($key, $locale) ? Lang::get($key, [], $locale) : str_replace('_', ' ', $value['attribute']);
        }

        if (isset($value['list'])) {
            return implode(Lang::get('core.list_separator', [], $locale), self::resolve($value['list'], $locale));
        }

        return $value;
    }
}
