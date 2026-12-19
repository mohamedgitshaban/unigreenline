<?php

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Database\Factories\CustomerCreditFactory;

/**
 * Money received from a customer that settles no invoice — they paid more than they owed, or owed nothing. It
 * is part of the customer's `credit_balance` and sits on Customer Credits (2500) until it is used or refunded.
 */
#[Fillable(['tenant_id', 'customer_id', 'payment_method_id', 'collected_by', 'amount', 'reference', 'payment_date', 'notes'])]
class CustomerCredit extends Model
{
    use HasFactory, HasUlids;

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

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** How the customer paid; none for a credit that came from goods returned, which was never a payment. */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    protected static function newFactory(): CustomerCreditFactory
    {
        return CustomerCreditFactory::new();
    }
}
