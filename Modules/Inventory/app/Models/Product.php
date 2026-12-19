<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Database\Factories\ProductFactory;
use Modules\Purchasing\Models\Supplier;

#[Fillable([
    'tenant_id', 'category_id', 'supplier_id', 'name', 'sku', 'pack_unit', 'pack_unit_id',
    'carton_qty', 'pack_cost_price', 'pack_selling_price', 'min_selling_price', 'discount_pct', 'tax_pct',
    'min_stock_cartons', 'reorder_level', 'lead_time_days', 'active',
])]
class Product extends Model
{
    use HasFactory, HasUlids;

    protected $appends = ['cost_price', 'selling_price'];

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

            $product->syncPackUnit();
        });
    }

    /**
     * The pack unit is one of the company's units, and `pack_unit` keeps its name beside it. Whichever of the two was
     * just set wins: a unit id copies its name onto the product; a bare name (imports, seeders) finds the company's
     * unit of that name, or adds it.
     */
    private function syncPackUnit(): void
    {
        if ($this->pack_unit_id !== null && ($this->isDirty('pack_unit_id') || ! $this->exists)) {
            $this->pack_unit = Unit::query()->whereKey($this->pack_unit_id)->value('name') ?? $this->pack_unit;
        } elseif (filled($this->pack_unit) && ($this->pack_unit_id === null || $this->isDirty('pack_unit'))) {
            $this->pack_unit_id = Unit::query()->firstOrCreate(['tenant_id' => $this->tenant_id, 'name' => $this->pack_unit])->id;
        }
    }

    protected function casts(): array
    {
        return [
            'carton_qty' => 'integer',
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
     * The unit the product's pack price is for — the smallest unit a customer can buy.
     */
    public function packUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'pack_unit_id');
    }

    /**
     * The packaging ladder, smallest unit first.
     */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->orderBy('position');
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
