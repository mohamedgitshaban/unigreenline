<?php

namespace Modules\Sales\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Database\Factories\SalesOrderLineFactory;

#[Fillable(['so_id', 'product_id', 'warehouse_id', 'batch_no', 'qty', 'unit', 'unit_id', 'base_qty', 'unit_price', 'discount_pct', 'free_qty', 'is_gift', 'subtotal', 'fulfilment_status', 'fulfilment_note', 'fulfilment_by', 'fulfilment_at'])]
class SalesOrderLine extends Model
{
    use HasFactory, HasUlids;

    public $timestamps = false;

    /** The warehouse has not looked at this item yet. */
    public const FULFILMENT_PENDING = 'pending';

    /** The warehouse has this item ready. */
    public const FULFILMENT_READY = 'ready';

    /** The warehouse does not have enough of this item; an administrator can move it to another warehouse. */
    public const FULFILMENT_SHORT = 'short';

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_price' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'free_qty' => 'integer',
            'is_gift' => 'boolean',
            'base_qty' => 'integer',
            'subtotal' => 'decimal:2',
            'fulfilment_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** Who said the item was ready or short. */
    public function fulfilmentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fulfilment_by');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected static function newFactory(): SalesOrderLineFactory
    {
        return SalesOrderLineFactory::new();
    }
}
