<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Lang;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Core\Support\TranslatableLine;

#[Fillable(['tenant_id', 'created_by', 'ref', 'ref_type', 'type', 'reversal_of', 'description', 'description_key', 'description_params', 'entry_date', 'posted', 'reversed_at'])]
class JournalEntry extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'posted' => 'boolean',
            'description_params' => 'array',
            'reversed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The description in the language of the current request. The stored (English) text when the entry has no key,
     * or its key has no line.
     */
    public function localizedDescription(): ?string
    {
        if ($this->description_key === null || ! Lang::has($this->description_key)) {
            return $this->description;
        }

        return TranslatableLine::render($this->description_key, $this->description_params ?? [], app()->getLocale());
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
