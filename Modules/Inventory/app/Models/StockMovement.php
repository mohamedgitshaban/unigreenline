<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Modules\Core\Models\User;
use Modules\Inventory\Database\Factories\StockMovementFactory;
use Modules\Inventory\Observers\InventoryBatchObserver;

/**
 * One line of the stock ledger: cartons and loose packs that entered (positive) or left (negative) a batch in a
 * warehouse, and why. Written by {@see InventoryBatchObserver} whenever a batch quantity
 * changes, so the movements of a batch always add up to what it holds. Never edited.
 */
#[Fillable([
    'tenant_id', 'warehouse_id', 'product_id', 'batch_id', 'batch_no', 'qty_cartons', 'qty_packs', 'unit_id', 'unit_qty',
    'unit_cost', 'is_free_gift', 'type', 'reference_type', 'reference_id', 'counterpart_warehouse_id', 'user_id', 'notes',
    'occurred_at',
])]
class StockMovement extends Model
{
    use HasFactory, HasUlids;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_cartons' => 'integer',
            'qty_packs' => 'integer',
            'unit_qty' => 'decimal:4',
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
     * The unit the order was placed in, for the movements that carry one.
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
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

    /**
     * Movements that put stock into a batch: more cartons, or (no carton change) more loose packs.
     */
    #[Scope]
    protected function received(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->where('qty_cartons', '>', 0)
            ->orWhere(fn (Builder $query) => $query->where('qty_cartons', 0)->where('qty_packs', '>', 0)));
    }

    /**
     * Movements that took stock out of a batch: fewer cartons, or (no carton change) fewer loose packs.
     */
    #[Scope]
    protected function issued(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->where('qty_cartons', '<', 0)
            ->orWhere(fn (Builder $query) => $query->where('qty_cartons', 0)->where('qty_packs', '<', 0)));
    }

    /**
     * Adds `carton_qty` (the packs in the product's carton) to every row, so {@see baseQty()} needs no query of its own.
     */
    #[Scope]
    protected function withCartonQty(Builder $query): Builder
    {
        return $query->addSelect(['carton_qty' => DB::table('product_units')->selectRaw('greatest(1, max(base_qty))')->whereColumn('product_units.product_id', 'stock_movements.product_id')]);
    }

    /**
     * SQL for what a movement moved, in packs (the smallest unit): its cartons at the product's carton size, plus its
     * loose packs. Cartons are only for showing a quantity: a sale of 25 packs from whole cartons is -3 cartons and +5
     * loose packs, which is -25 here, so sums and signs are taken from this and never from `qty_cartons` alone.
     */
    public static function baseQtySql(): string
    {
        $cartonQty = '(select greatest(1, coalesce(max(base_qty), 1)) from product_units where product_units.product_id = stock_movements.product_id)';

        return "(stock_movements.qty_cartons * {$cartonQty} + stock_movements.qty_packs)";
    }

    /**
     * What the movement moved, in packs: positive when stock came in, negative when it left.
     */
    public function baseQty(): int
    {
        $cartonQty = max(1, (int) ($this->getAttribute('carton_qty') ?? $this->product?->carton_qty ?? 1));

        return $this->qty_cartons * $cartonQty + $this->qty_packs;
    }

    public function direction(): string
    {
        return $this->qty_cartons > 0 || ($this->qty_cartons === 0 && $this->qty_packs >= 0) ? 'in' : 'out';
    }

    protected static function newFactory(): StockMovementFactory
    {
        return StockMovementFactory::new();
    }
}
