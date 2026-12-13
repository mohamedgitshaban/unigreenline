<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Accounting\Database\Factories\AccountFactory;
use Modules\Core\Models\Tenant;

#[Fillable(['tenant_id', 'code', 'name', 'type', 'level', 'parent_id', 'active', 'accepts_payments'])]
class Account extends Model
{
    use HasFactory, HasUlids;

    /** Account types whose balance increases on the debit side. */
    private const DEBIT_NORMAL_TYPES = ['Asset', 'Expense'];

    /** @var array<int, string> */
    public const TYPES = ['Asset', 'Liability', 'Equity', 'Revenue', 'Expense'];

    /**
     * Codes that auto-posting logic (sales, purchasing, expenses, recap,
     * manufacturing) looks accounts up by. They can't be deleted, re-coded
     * or re-typed.
     *
     * @var array<int, string>
     */
    public const SYSTEM_CODES = ['1110', '1120', '1200', '1300', '1350', '1400', '1590', '1600', '2100', '2200', '2210', '2300', '2400', '2500', '3300', '4100', '4300', '4400', '5100', '5200', '6100', '6300', '6400', '6500', '6600', '6700'];

    /** The system accounts every company receives money into; they always accept payments. */
    public const PAYMENT_CODES = ['1110', '1120'];

    protected $table = 'chart_of_accounts';

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'balance' => 'decimal:2',
            'active' => 'boolean',
            'accepts_payments' => 'boolean',
        ];
    }

    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function isSystemAccount(): bool
    {
        return in_array($this->code, self::SYSTEM_CODES, true);
    }

    /**
     * True when changing the code or type could corrupt existing postings.
     */
    public function isLocked(): bool
    {
        return $this->isSystemAccount() || $this->journalLines()->exists();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * Applies a debit/credit pair to this account's running balance,
     * respecting which side is that account type's normal balance
     * (debit increases Asset/Expense; credit increases Liability/Equity/Revenue).
     */
    public function applyPosting(float $debit, float $credit): void
    {
        $delta = in_array($this->type, self::DEBIT_NORMAL_TYPES, true)
            ? $debit - $credit
            : $credit - $debit;

        $this->increment('balance', $delta);
    }

    protected static function newFactory(): AccountFactory
    {
        return AccountFactory::new();
    }
}
