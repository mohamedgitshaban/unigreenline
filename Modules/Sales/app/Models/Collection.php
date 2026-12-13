<?php

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Concerns\HasDocumentNumber;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Database\Factories\CollectionFactory;

#[Fillable(['tenant_id', 'invoice_id', 'customer_id', 'account_id', 'collected_by', 'amount', 'method', 'reference', 'payment_date', 'notes'])]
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

    /** How a payment can be made, in the order a form lists them. Cash is booked to the till, the rest to the bank. */
    public const METHODS = ['Cash', 'Bank Transfer', 'Cheque', 'Credit Card', 'Other'];

    /** The method a collection takes when none is given. */
    public const DEFAULT_METHOD = 'Cash';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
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

    /** The chart account the money was paid into. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    protected static function newFactory(): CollectionFactory
    {
        return CollectionFactory::new();
    }
}
