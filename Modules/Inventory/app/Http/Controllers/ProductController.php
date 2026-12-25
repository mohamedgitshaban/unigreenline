<?php

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Controllers\Concerns\Exportable;
use Modules\Core\Http\Controllers\Concerns\Filterable;
use Modules\Core\Http\Controllers\Concerns\ImportsSpreadsheets;
use Modules\Core\Http\Controllers\Concerns\ManagesRecords;
use Modules\Core\Http\Controllers\Concerns\ServesLookups;
use Modules\Core\Http\Controllers\Concerns\Sortable;
use Modules\Core\Services\AuditLogService;
use Modules\Core\Support\BusinessDate;
use Modules\Inventory\Http\Requests\StoreProductRequest;
use Modules\Inventory\Http\Requests\UpdateProductRequest;
use Modules\Inventory\Http\Resources\InventoryBatchResource;
use Modules\Inventory\Http\Resources\ProductResource;
use Modules\Inventory\Http\Resources\ProductUnitResource;
use Modules\Inventory\Imports\ProductImport;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Services\ManualGoodsReceiptService;
use Modules\Inventory\Services\ProductCodeGenerator;
use Modules\Inventory\Services\ProductUnitService;
use Modules\Inventory\Services\UnitConverter;
use Modules\Inventory\Support\OldBatches;

class ProductController extends Controller
{
    use Exportable, Filterable, ImportsSpreadsheets, ManagesRecords, ServesLookups, Sortable;

    private const RELATIONS = ['category', 'supplier', 'packUnit', 'units.unit'];

    private const BATCH_RELATIONS = [
        'warehouse',
        'warehouse.manager',
        'warehouse.manager.roles.permissions',
        'warehouse.manager.permissions',
    ];

    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly ProductUnitService $productUnits,
        private readonly ProductCodeGenerator $codes,
        private readonly ManualGoodsReceiptService $receipts,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Product::class);

        $query = Product::query()->where('tenant_id', $request->user()->tenant_id);

        if ($this->isLookupOnly($request)) {
            return $this->lookupResponse($request, $query);
        }

        $query->with(self::RELATIONS)->withCount('batches');

        $this->applyFilters($request, $query, ['name', 'sku', 'brand', 'category.name', 'supplier.name']);

        $this->applySorting($request, $query);

        if ($export = $this->exportIfRequested(
            $request, $query,
            ['ID', 'SKU', 'Name', 'Brand', 'Pack Unit', 'Carton Qty', 'Cost Price', 'Selling Price', 'Tax %', 'Active'],
            fn (Product $p) => [$p->id, $p->sku, $p->name, $p->brand, $p->pack_unit, $p->carton_qty, $p->cost_price, $p->selling_price, $p->tax_pct, $p->active ? 'Yes' : 'No'],
            'products',
        )) {
            return $export;
        }

        $products = $query->paginate($request->integer('per_page', 15))->withQueryString();

        return ProductResource::collection($products);
    }

    public function show(Request $request, string $id)
    {
        $product = $this->findForTenant($request, $id);

        $this->authorize('view', $product);

        return new ProductResource($product);
    }

    /**
     * A product's batches as their own paginated list, so a product with
     * many batches doesn't have to return all of them from show.
     */
    /**
     * Every unit the product is packed in, smallest first. One entry means a single-unit product.
     */
    public function units(Request $request, string $id, UnitConverter $converter)
    {
        $product = $this->findForTenant($request, $id);
        $levels = $converter->levels($product)->each(fn ($level) => $level->setRelation('product', $product));

        return ProductUnitResource::collection($levels->values())->additional(['meta' => [
            'multi_unit' => $levels->count() > 1,
            'carton_qty' => $product->carton_qty,
        ]]);
    }

    public function batches(Request $request, string $id, OldBatches $oldBatches)
    {
        $product = Product::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $product);

        $query = $product->batches()->getQuery()->with(self::BATCH_RELATIONS);

        $this->applyFilters($request, $query, ['batch_no', 'warehouse.name']);

        $this->applySorting($request, $query);

        $batches = $query->paginate($request->integer('per_page', 10))->withQueryString();

        $old = $oldBatches->flags($batches->getCollection());
        $batches->getCollection()->each(fn (InventoryBatch $batch) => $batch->setAttribute('is_old_batch', $old[$batch->id]));

        return InventoryBatchResource::collection($batches);
    }

    public function store(StoreProductRequest $request)
    {
        $data = $request->validated();
        $data['tenant_id'] = $request->user()->tenant_id;
        $levels = $data['units'] ?? null;
        $openingStock = $data['opening_stock'] ?? null;
        unset($data['units'], $data['opening_stock']);

        // `pack_unit` is sent as the id of one of the company's units; the product keeps it as `pack_unit_id`.
        $data['pack_unit_id'] = $data['pack_unit'] ?? $levels[0]['unit_id'] ?? null;
        unset($data['pack_unit']);

        $data['sku'] = filled($data['sku'] ?? null) ? $data['sku'] : $this->codes->next($data['tenant_id']);

        if ($levels !== null) {
            $data['carton_qty'] = $this->productUnits->cartonQty($levels);
        }

        $product = DB::transaction(function () use ($data, $levels, $openingStock, $request) {
            $product = Product::create($data);

            if ($levels !== null) {
                $this->productUnits->sync($product, $levels);
            }

            if ($openingStock !== null) {
                $this->receipts->receive(
                    $openingStock + ['tenant_id' => $product->tenant_id, 'product_id' => $product->id],
                    ['actor_id' => $request->user()->id, 'actor_name' => $request->user()->name, 'ip_address' => $request->ip()],
                    'opening_stock',
                );
            }

            return $product;
        });

        $this->auditLog->record([
            'module' => 'inventory',
            'entity_type' => 'Product',
            'entity_id' => $product->id,
            'operation' => 'INSERT',
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
            'tenant_id' => $request->user()->tenant_id,
            'new_values' => $product->only(['name', 'sku']),
            'ip_address' => $request->ip(),
        ]);

        return (new ProductResource($this->findForTenant($request, $product->id)))->response()->setStatusCode(201);
    }

    public function update(UpdateProductRequest $request, Product $product)
    {
        $data = $request->validated();
        $levels = $data['units'] ?? null;
        unset($data['units']);

        // The carton size comes from the units when they are sent; the stock is counted again from the size it had.
        if ($levels !== null) {
            unset($data['carton_qty']);
        }

        if (array_key_exists('pack_unit', $data)) {
            $data['pack_unit_id'] = $data['pack_unit'];
            unset($data['pack_unit']);
        }

        $prevValues = $product->only(array_keys($data));

        DB::transaction(function () use ($product, $data, $levels) {
            $product->update($data);

            if ($levels !== null) {
                $this->productUnits->sync($product, $levels);
            }
        });

        $this->auditLog->record([
            'module' => 'inventory',
            'entity_type' => 'Product',
            'entity_id' => $product->id,
            'operation' => 'UPDATE',
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
            'tenant_id' => $request->user()->tenant_id,
            'prev_values' => $prevValues,
            'new_values' => $product->only(array_keys($data)),
            'ip_address' => $request->ip(),
        ]);

        return new ProductResource($this->findForTenant($request, $product->id));
    }

    private function findForTenant(Request $request, string $id): Product
    {
        return Product::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with(self::RELATIONS)
            ->withCount('batches')
            ->findOrFail($id);
    }

    public function destroy(Request $request, Product $product)
    {
        return $this->destroyRecord($request, $product, 'inventory', 'Product');
    }

    public function import(Request $request)
    {
        $this->authorize('create', Product::class);

        return $this->runImport($request, new ProductImport($request->user()));
    }

    public function importTemplate(Request $request)
    {
        $this->authorize('create', Product::class);

        return $this->templateResponse(new ProductImport($request->user()), 'products');
    }

    /**
     * Every warehouse holding sellable stock of this product, so an order
     * line can pick which warehouse to draw from. Open to anyone who can
     * view inventory or sales, since reps pick warehouses while ordering.
     * Cartons reserved for a manufacturing order are not counted as available.
     */
    public function availability(Request $request, string $id)
    {
        $product = Product::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
        $cartonQty = max(1, (int) $product->carton_qty);

        // Cartons nobody has reserved. Free-gift batches are counted on their own: only gift lines can take them.
        $free = 'GREATEST(inventory_batches.qty_cartons - inventory_batches.reserved_cartons, 0)';

        $rows = $product->batches()->getQuery()
            ->join('warehouses', 'warehouses.id', '=', 'inventory_batches.warehouse_id')
            ->where(fn ($query) => $query->whereColumn('inventory_batches.qty_cartons', '>', 'inventory_batches.reserved_cartons')->orWhere('inventory_batches.qty_packs', '>', 0))
            ->where('warehouses.status', 'active')
            ->where('inventory_batches.exp_date', '>', BusinessDate::todayString())
            ->groupBy('warehouses.id', 'warehouses.name', 'warehouses.city', 'warehouses.governorate')
            ->select(['warehouses.id', 'warehouses.name', 'warehouses.city', 'warehouses.governorate'])
            ->selectRaw("SUM(CASE WHEN inventory_batches.is_free_gift = 0 THEN {$free} ELSE 0 END) as available_cartons")
            ->selectRaw("SUM(CASE WHEN inventory_batches.is_free_gift = 0 THEN {$free} * ? + inventory_batches.qty_packs ELSE 0 END) as available_packs", [$cartonQty])
            ->selectRaw('SUM(CASE WHEN inventory_batches.is_free_gift = 0 THEN inventory_batches.reserved_cartons ELSE 0 END) as reserved_cartons')
            ->selectRaw('SUM(CASE WHEN inventory_batches.is_free_gift = 0 THEN 1 ELSE 0 END) as batches_count')
            ->selectRaw('MIN(CASE WHEN inventory_batches.is_free_gift = 0 THEN inventory_batches.exp_date END) as nearest_expiry')
            ->selectRaw("SUM(CASE WHEN inventory_batches.is_free_gift = 1 THEN {$free} ELSE 0 END) as gift_cartons")
            ->selectRaw("SUM(CASE WHEN inventory_batches.is_free_gift = 1 THEN {$free} * ? + inventory_batches.qty_packs ELSE 0 END) as gift_packs", [$cartonQty])
            ->orderByDesc('available_packs')
            ->get();

        return response()->json(['data' => [
            'product_id' => $product->id,
            'carton_qty' => $product->carton_qty,
            'total_available_cartons' => (int) $rows->sum('available_cartons'),
            // Whole cartons and loose packs together, in the product's smallest unit.
            'total_available_base_units' => (int) $rows->sum('available_packs'),
            'total_gift_cartons' => (int) $rows->sum('gift_cartons'),
            'total_gift_base_units' => (int) $rows->sum('gift_packs'),
            'warehouses' => $rows->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'city' => $row->city,
                'governorate' => $row->governorate,
                'available_cartons' => (int) $row->available_cartons,
                'available_base_units' => (int) $row->available_packs,
                'gift_cartons' => (int) $row->gift_cartons,
                'gift_base_units' => (int) $row->gift_packs,
                'reserved_cartons' => (int) $row->reserved_cartons,
                'batches_count' => (int) $row->batches_count,
                'nearest_expiry' => $row->nearest_expiry === null ? null : substr((string) $row->nearest_expiry, 0, 10),
            ])->values(),
        ]]);
    }

    /**
     * The brand names already used on products, for a type-ahead on the product form so the same brand is not
     * typed three different ways (GET /brands, `?search=` narrows).
     */
    public function brands(Request $request)
    {
        $this->authorize('viewAny', Product::class);

        $validated = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:255']]);

        $brands = Product::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereNotNull('brand')->where('brand', '!=', '')
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('brand', 'like', '%'.addcslashes($validated['search'], '\\%_').'%'))
            ->distinct()->orderBy('brand')
            ->limit($request->integer('per_page', 15))
            ->pluck('brand');

        return response()->json(['data' => $brands->map(fn (string $brand) => ['name' => $brand])->values()]);
    }
}
