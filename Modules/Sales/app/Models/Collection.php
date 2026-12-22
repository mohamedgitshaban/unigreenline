<?php

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Models\Concerns\HasDocumentNumber;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Database\Factories\CollectionFactory;

#[Fillable(['tenant_id', 'invoice_id', 'customer_id', 'account_id', 'payment_method_id', 'collected_by', 'amount', 'status', 'confirmed_by', 'confirmed_at', 'rejected_by', 'rejected_at', 'rejection_reason', 'reference', 'payment_date', 'notes'])]
class Collection extends Model
{
    use HasDocumentNumber, HasFactory, HasUlids;

    /**
     * @return array{0: string, 1: string}
     */
    public static function documentSequence(): array
    {
        return ['collection', 'COL-'];
    }

    public const UPDATED_AT = null;

    /** Taken by a sales rep; finance has not yet said it received the money. */
    public const STATUS_PENDING = 'pending';

    /** Finance has the money (or finance took it themselves). */
    public const STATUS_CONFIRMED = 'confirmed';

    /** Finance did not receive it: the collection was undone and no longer counts. */
    public const STATUS_REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** How the customer paid. */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** The chart account the money was paid into: the method's account when it was taken. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Collections that still count: everything except the ones finance rejected.
     *
     * @param  Builder<Collection>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), '!=', self::STATUS_REJECTED);
    }

    protected static function newFactory(): CollectionFactory
    {
        return CollectionFactory::new();
    }
}
