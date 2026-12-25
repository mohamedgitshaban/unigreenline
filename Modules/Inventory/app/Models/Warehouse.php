<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Database\Factories\WarehouseFactory;
use Modules\Inventory\Support\WarehouseAccess;

#[Fillable([
    'tenant_id', 'name', 'city', 'governorate', 'address', 'manager_id', 'manager_name',
    'temperature', 'capacity', 'phone', 'status',
])]
class Warehouse extends Model
{
    use HasFactory, HasUlids;

    /** Mirrors this table's DB-level defaults — see CRM's Customer model for why. */
    protected $attributes = [
        'status' => 'active',
        'stock_value' => 0,
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'stock_value' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(InventoryBatch::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_warehouses');
    }

    /**
     * Warehouse-level scoping (spec §2, layer 1): a user sees the warehouses they are
     * assigned to or manage, and those of everyone who reports to them, unless they hold
     * a role with oversight across the whole tenant (see {@see WarehouseAccess}). This is
     * a plain Eloquent scope/method, not a Gate/Policy check, so CoreServiceProvider's
     * `Gate::before` bypass for Administrator never reaches it — the roles with full
     * access are listed in WarehouseAccess explicitly.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        $ids = app(WarehouseAccess::class)->idsFor($user);

        return $ids === null ? $query : $query->whereIn($query->qualifyColumn('id'), $ids);
    }

    public function isVisibleTo(User $user): bool
    {
        return app(WarehouseAccess::class)->canSee($user, $this->id);
    }

    /**
     * What every batch in this warehouse is worth: its whole cartons and its loose packs (a pack is a carton's
     * cost divided by the packs in a carton) at what the batch cost when it was received (a free gift costs
     * nothing), which is also what the ledger's Inventory account (1300) is posted with. The product's own cost is a
     * price list figure and says nothing about what is on the shelf.
     */
    public function recalculateStockValue(): void
    {
        $value = $this->batches()
            ->leftJoinSub(Product::cartonSizes(), 'sizes', 'sizes.product_id', '=', 'inventory_batches.product_id')
            ->selectRaw('COALESCE(SUM((inventory_batches.qty_cartons * COALESCE(sizes.carton_qty, 1) + inventory_batches.qty_packs) * inventory_batches.cost_per_carton / COALESCE(sizes.carton_qty, 1)), 0) as total')
            ->value('total');

        $this->forceFill(['stock_value' => $value])->save();
    }

    protected static function newFactory(): WarehouseFactory
    {
        return WarehouseFactory::new();
    }
}
