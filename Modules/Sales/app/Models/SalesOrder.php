<?php

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Models\Concerns\HasDocumentNumber;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Core\Support\DataScope;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Database\Factories\SalesOrderFactory;

#[Fillable([
    'tenant_id', 'customer_id', 'sales_rep_id', 'warehouse_id', 'status', 'payment_method_id',
    'grace_period', 'due_date', 'invoice_discount', 'invoice_discount_pct', 'shipping_cost', 'shipping_charged',
    'subtotal', 'tax_amount', 'total', 'stock_deducted', 'notes', 'order_date', 'delivery_date',
])]
class SalesOrder extends Model
{
    use HasDocumentNumber, HasFactory, HasUlids;

    /**
     * @return array{0: string, 1: string}
     */
    public static function documentSequence(): array
    {
        return ['sales_order', 'SO-'];
    }

    protected function casts(): array
    {
        return [
            'grace_period' => 'integer',
            'due_date' => 'date',
            'invoice_discount' => 'decimal:2',
            'invoice_discount_pct' => 'decimal:2',
            'shipping_cost' => 'decimal:2',
            'shipping_charged' => 'boolean',
            'delivery_date' => 'date',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'stock_deducted' => 'boolean',
            'order_date' => 'date',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The method a cash sale is paid by; none means the order is on credit. */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * Adds what readiness() needs to a list of orders in two counts instead of a query per order.
     *
     * @param  Builder<SalesOrder>  $query
     */
    #[Scope]
    protected function withReadiness(Builder $query): void
    {
        $query->withCount([
            'lines as pending_lines_count' => fn ($lines) => $lines->where('fulfilment_status', SalesOrderLine::FULFILMENT_PENDING),
            'lines as short_lines_count' => fn ($lines) => $lines->where('fulfilment_status', SalesOrderLine::FULFILMENT_SHORT),
        ]);
    }

    /**
     * Where the warehouse is with this order: `ready` when every item is ready, `short` when any item is short,
     * otherwise `pending`. Only a `ready` order can be invoiced.
     */
    public function readiness(): string
    {
        if (array_key_exists('short_lines_count', $this->attributes)) {
            $short = (int) $this->attributes['short_lines_count'];
            $pending = (int) ($this->attributes['pending_lines_count'] ?? 0);
        } else {
            $statuses = ($this->relationLoaded('lines') ? $this->lines : $this->lines()->get(['fulfilment_status']))->pluck('fulfilment_status');
            $short = $statuses->filter(fn ($status) => $status === SalesOrderLine::FULFILMENT_SHORT)->count();
            $pending = $statuses->filter(fn ($status) => $status === SalesOrderLine::FULFILMENT_PENDING)->count();
        }

        return match (true) {
            $short > 0 => SalesOrderLine::FULFILMENT_SHORT,
            $pending > 0 => SalesOrderLine::FULFILMENT_PENDING,
            default => SalesOrderLine::FULFILMENT_READY,
        };
    }

    public function isOnCredit(): bool
    {
        return $this->payment_method_id === null;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_rep_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class, 'so_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'so_id');
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class, 'so_id');
    }

    /**
     * Ownership scoping (spec §2): a user whose data scope is `team` (a Sales Rep by default) sees only
     * the orders of themselves and of everyone who reports to them; any other user holding
     * sales.view permission sees every order. See {@see DataScope}.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        return app(DataScope::class)->constrain($query, $user, 'sales_rep_id');
    }

    protected static function newFactory(): SalesOrderFactory
    {
        return SalesOrderFactory::new();
    }
}
