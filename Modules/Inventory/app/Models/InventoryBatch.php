<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\Tenant;
use LogicException;
use Modules\Inventory\Database\Factories\InventoryBatchFactory;
use Modules\Inventory\Support\BatchQuantity;

#[Fillable([
    'tenant_id', 'product_id', 'warehouse_id', 'batch_no', 'mfg_date', 'exp_date',
    'rcv_date', 'qty_cartons', 'qty_packs', 'cost_per_carton', 'is_free_gift', 'source_po_id',
])]
class InventoryBatch extends Model
{
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'mfg_date' => 'date',
            'exp_date' => 'date',
            'rcv_date' => 'date',
            'qty_cartons' => 'integer',
            'qty_packs' => 'integer',
            'reserved_cartons' => 'integer',
            'cost_per_carton' => 'decimal:2',
            'is_free_gift' => 'boolean',
        ];
    }

    /**
     * Cartons that can be taken by anyone: on hand and not reserved.
     */
    public function freeCartons(): int
    {
        return max(0, $this->qty_cartons - $this->reserved_cartons);
    }

    /**
     * Every pack in the batch: whole cartons at `$cartonQty` packs each, plus the loose packs.
     */
    public function totalPacks(int $cartonQty): int
    {
        return BatchQuantity::total((int) $this->qty_cartons, (int) $this->qty_packs, $cartonQty);
    }

    /**
     * Packs anyone may take: the unreserved cartons plus the loose packs. Reserved cartons belong to the document
     * that reserved them.
     */
    public function freePacks(int $cartonQty): int
    {
        return $this->freeCartons() * $cartonQty + (int) $this->qty_packs;
    }

    /**
     * Whether the batch holds nothing at all, neither whole cartons nor loose packs.
     */
    public function isEmpty(): bool
    {
        return (int) $this->qty_cartons === 0 && (int) $this->qty_packs === 0;
    }

    /**
     * Batches that still hold something: whole cartons or loose packs.
     */
    #[Scope]
    protected function inStock(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->where('qty_cartons', '>', 0)->orWhere('qty_packs', '>', 0));
    }

    /**
     * Takes (negative) or puts back (positive) exactly this many packs, opening a carton when the loose packs run
     * out and folding loose packs back into a carton when they reach `$cartonQty`. Both columns change in one write,
     * so the stock ledger sees a single movement.
     *
     * @throws LogicException When more is taken than the batch holds free.
     */
    public function applyPackDelta(int $deltaPacks, int $cartonQty): void
    {
        if ($deltaPacks < 0 && -$deltaPacks > $this->freePacks($cartonQty)) {
            throw new LogicException("Batch {$this->batch_no} does not hold enough free packs: ".-$deltaPacks.' asked, '.$this->freePacks($cartonQty).' free.');
        }

        $split = BatchQuantity::split($this->totalPacks($cartonQty) + $deltaPacks, $cartonQty);

        $this->update(['qty_cartons' => $split['cartons'], 'qty_packs' => $split['packs']]);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    protected static function newFactory(): InventoryBatchFactory
    {
        return InventoryBatchFactory::new();
    }
}
