<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Lang;
use Modules\Core\Database\Factories\NotificationFactory;

#[Fillable([
    'tenant_id', 'user_id', 'actor_id', 'type', 'title', 'body', 'translation_key', 'translation_params', 'icon', 'link_module', 'link_entity', 'link_id', 'link_url', 'unread',
])]
class Notification extends Model
{
    /** @use HasFactory<NotificationFactory> */
    use HasFactory, HasUlids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'unread' => 'boolean',
            'translation_params' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Makes a notification whose words are looked up in the language of whoever reads it.
     *
     * `$key` names a language group with a `title` and a `body` line (`sales.notifications.credit_warning`), and
     * `$params` fills their placeholders. A param is plain data (a name, a number, a date: kept as it is), or a
     * word to translate when the notification is read:
     *
     *     ['term' => 'core.change_verbs.updated']                         one language line
     *     ['term' => 'x.y', 'params' => [...], 'default' => 'text']      a line with its own placeholders, and what to show if it is missing
     *     ['attribute' => 'unit_price']                                   a field name, as validation messages call it
     *     ['list' => [...]]                                               several of the above, joined
     *
     * The English text is stored in `title` and `body` as well, for searching and for rows without a key.
     *
     * @param  array<string, mixed>  $attributes  The other columns (tenant_id, user_id, type, link_*, ...).
     * @param  array<string, mixed>  $params
     */
    public static function announce(array $attributes, string $key, array $params = []): static
    {
        return static::create($attributes + [
            'title' => self::line("{$key}.title", $params, 'en'),
            'body' => self::line("{$key}.body", $params, 'en'),
            'translation_key' => $key,
            'translation_params' => $params,
        ]);
    }

    /**
     * The title in the language of the current request; the stored one when there is no key (or it has no line).
     */
    public function localizedTitle(): string
    {
        return $this->localized('title');
    }

    public function localizedBody(): string
    {
        return $this->localized('body');
    }

    private function localized(string $part): string
    {
        $key = $this->translation_key;

        if ($key === null || ! Lang::has("{$key}.{$part}", null, true)) {
            return (string) $this->getAttribute($part);
        }

        return self::line("{$key}.{$part}", $this->translation_params ?? [], app()->getLocale());
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function line(string $key, array $params, string $locale): string
    {
        return Lang::get($key, self::resolve($params, $locale), $locale);
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array<array-key, mixed>
     */
    private static function resolve(array $params, string $locale): array
    {
        return array_map(fn (mixed $value) => self::resolveParam($value, $locale), $params);
    }

    private static function resolveParam(mixed $value, string $locale): mixed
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

    protected static function newFactory(): NotificationFactory
    {
        return NotificationFactory::new();
    }
}
