<?php

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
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

#[Fillable(['tenant_id', 'invoice_id', 'customer_id', 'account_id', 'payment_method_id', 'collected_by', 'amount', 'reference', 'payment_date', 'notes'])]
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

    protected static function newFactory(): CollectionFactory
    {
        return CollectionFactory::new();
    }
}
