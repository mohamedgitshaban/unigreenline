<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Lang;
use Modules\Core\Models\User;
use Modules\Inventory\Database\Factories\StockMovementFactory;
use Modules\Inventory\Observers\InventoryBatchObserver;

/**
 * One line of the stock ledger: cartons that entered (positive) or left (negative) a batch in a warehouse,
 * and why. Written by {@see InventoryBatchObserver} whenever a batch quantity
 * changes, so the movements of a batch always add up to what it holds. Never edited.
 */
#[Fillable([
    'tenant_id', 'warehouse_id', 'product_id', 'batch_id', 'batch_no', 'qty_cartons', 'unit_cost', 'is_free_gift',
    'type', 'reference_type', 'reference_id', 'counterpart_warehouse_id', 'user_id', 'notes', 'occurred_at',
])]
class StockMovement extends Model
{
    use HasFactory, HasUlids;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_cartons' => 'integer',
            'unit_cost' => 'decimal:2',
            'is_free_gift' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function counterpartWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'counterpart_warehouse_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * What a movement type is called to a person, in the language of the request (see `inventory.movement_types`).
     * A type with no translation is shown as its code.
     */
    public static function label(string $type): string
    {
        $key = "inventory.movement_types.{$type}";

        return Lang::has($key) ? __($key) : $type;
    }

    public function direction(): string
    {
        return $this->qty_cartons >= 0 ? 'in' : 'out';
    }

    protected static function newFactory(): StockMovementFactory
    {
        return StockMovementFactory::new();
    }
}
