<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Database\Factories\ProductFactory;
use Modules\Purchasing\Models\Supplier;

#[Fillable([
    'tenant_id', 'category_id', 'supplier_id', 'name', 'sku',
    'pack_cost_price', 'pack_selling_price', 'min_selling_price', 'discount_pct', 'tax_pct',
    'min_stock_cartons', 'reorder_level', 'lead_time_days', 'active',
])]
class Product extends Model
{
    use HasFactory, HasUlids;

    protected $appends = ['cost_price', 'selling_price'];

    /** The carton size and the pack unit both come from the packaging ladder, so it always travels with the product. */
    protected $with = ['units'];

    /** Mirrors this table's DB-level defaults — see CRM's Customer model for why. */
    protected $attributes = [
        'discount_pct' => 0,
        'tax_pct' => 14,
        'min_stock_cartons' => 0,
        'reorder_level' => 0,
        'active' => true,
    ];

    /**
     * A product's brand is its supplier's name, never typed in: it is copied onto the product whenever the product is
     * saved with a new supplier (and onto its products when the supplier is renamed, see InventoryServiceProvider), so
     * filters, searches and reports can keep reading it from the product's own row.
     */
    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            if (! $product->exists || $product->isDirty('supplier_id')) {
                $product->brand = $product->supplier_id === null ? null : Supplier::query()->whereKey($product->supplier_id)->value('name');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'pack_cost_price' => 'decimal:2',
            'pack_selling_price' => 'decimal:2',
            'min_selling_price' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'tax_pct' => 'decimal:2',
            'min_stock_cartons' => 'integer',
            'reorder_level' => 'integer',
            'lead_time_days' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * cost_price and selling_price are computed, not stored — see the
     * migration's docblock for why.
     */
    protected function costPrice(): Attribute
    {
        // number_format, not round(): pack_cost_price is a decimal-cast
        // string, and every other money field in this API serializes as a
        // fixed 2-decimal string — this keeps cost_price consistent with them.
        return Attribute::get(fn () => number_format($this->pack_cost_price * $this->carton_qty, 2, '.', ''));
    }

    protected function sellingPrice(): Attribute
    {
        return Attribute::get(fn () => number_format($this->pack_selling_price * $this->carton_qty, 2, '.', ''));
    }

    /**
     * Base units in the product's largest unit — its stock unit, the carton. A product packed in one unit only has
     * cartons of one.
     */
    protected function cartonQty(): Attribute
    {
        return Attribute::get(fn () => max(1, (int) $this->units->max('base_qty')));
    }

    /**
     * The unit the product's pack price is for: the smallest unit in its ladder, the one a customer can buy least of.
     * Read it through `units.unit` when many products are listed.
     */
    protected function packUnit(): Attribute
    {
        return Attribute::get(fn () => $this->units->first()?->unit);
    }

    /**
     * Each product's carton size, for queries that join it as a table (`joinSub(Product::cartonSizes(), 'pc', ...)`)
     * and read `COALESCE(pc.carton_qty, 1)`: the same figure as `carton_qty`, worked out in SQL.
     */
    public static function cartonSizes(): QueryBuilder
    {
        return DB::table('product_units')->select('product_id')->selectRaw('MAX(base_qty) as carton_qty')->groupBy('product_id');
    }

    /**
     * The packaging ladder, smallest unit first.
     */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->orderBy('position');
    }

    /**
     * How many of `$level` the next larger unit holds — the `contains` the API shows for it, since the API lists the
     * ladder largest first. Null for the largest unit, which has nothing above it. The ladder is stored the other way
     * round: a unit's own `contains` is how many of the previous, smaller unit it holds.
     */
    public function countInNextLargerUnit(ProductUnit $level): ?int
    {
        return $this->units->firstWhere('position', $level->position + 1)?->contains;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(InventoryBatch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    protected static function newFactory(): ProductFactory
    {
        return ProductFactory::new();
    }
}
