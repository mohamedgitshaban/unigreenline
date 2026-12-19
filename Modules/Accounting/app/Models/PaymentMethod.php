<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Database\Factories\PaymentMethodFactory;
use Modules\Core\Models\Tenant;

/**
 * How money is paid or received, and the chart account it moves through. Every collection, customer payment, supplier
 * payment, expense and payroll payment names one, and its journal entry goes to that method's account. A sale that
 * names one is a cash sale (paid on delivery); a sale with none is on credit.
 */
#[Fillable(['tenant_id', 'account_id', 'name', 'kind', 'active'])]
class PaymentMethod extends Model
{
    use HasFactory, HasUlids;

    public const KIND_CASH = 'cash';

    /** @var array<int, string> */
    public const KINDS = ['cash', 'bank_transfer', 'cheque', 'credit_card', 'other'];

    /**
     * What every company starts with: the methods it always had, on the Cash (1110) and Bank (1120) accounts.
     *
     * @var array<int, array{name: string, kind: string, account: string}>
     */
    public const DEFAULTS = [
        ['name' => 'Cash', 'kind' => 'cash', 'account' => '1110'],
        ['name' => 'Bank Transfer', 'kind' => 'bank_transfer', 'account' => '1120'],
        ['name' => 'Cheque', 'kind' => 'cheque', 'account' => '1120'],
        ['name' => 'Credit Card', 'kind' => 'credit_card', 'account' => '1120'],
        ['name' => 'Other', 'kind' => 'other', 'account' => '1120'],
    ];

    protected $attributes = ['kind' => 'other', 'active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function isCash(): bool
    {
        return $this->kind === self::KIND_CASH;
    }

    /**
     * @param  Builder<PaymentMethod>  $query
     * @return Builder<PaymentMethod>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The chart account a payment by this method moves through. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    protected static function newFactory(): PaymentMethodFactory
    {
        return PaymentMethodFactory::new();
    }
}
