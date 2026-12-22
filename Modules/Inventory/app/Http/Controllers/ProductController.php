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
use Modules\Inventory\Http\Requests\StoreProductRequest;
use Modules\Inventory\Http\Requests\UpdateProductRequest;
use Modules\Inventory\Http\Resources\InventoryBatchResource;
use Modules\Inventory\Http\Resources\ProductResource;
use Modules\Inventory\Imports\ProductImport;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Services\ManualGoodsReceiptService;
use Modules\Inventory\Services\ProductCodeGenerator;
use Modules\Inventory\Services\ProductUnitService;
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

        $rows = $product->batches()->getQuery()
            ->join('warehouses', 'warehouses.id', '=', 'inventory_batches.warehouse_id')
            ->whereColumn('inventory_batches.qty_cartons', '>', 'inventory_batches.reserved_cartons')
            ->where('warehouses.status', 'active')
            ->whereDate('inventory_batches.exp_date', '>=', now()->toDateString())
            ->groupBy('warehouses.id', 'warehouses.name', 'warehouses.city', 'warehouses.governorate')
            ->orderByDesc(DB::raw('SUM(inventory_batches.qty_cartons - inventory_batches.reserved_cartons)'))
            ->get([
                'warehouses.id', 'warehouses.name', 'warehouses.city', 'warehouses.governorate',
                DB::raw('SUM(inventory_batches.qty_cartons - inventory_batches.reserved_cartons) as available_cartons'),
                DB::raw('SUM(inventory_batches.reserved_cartons) as reserved_cartons'),
                DB::raw('COUNT(*) as batches_count'),
                DB::raw('MIN(inventory_batches.exp_date) as nearest_expiry'),
            ]);

        return response()->json(['data' => [
            'product_id' => $product->id,
            'carton_qty' => $product->carton_qty,
            'total_available_cartons' => (int) $rows->sum('available_cartons'),
            'total_available_base_units' => (int) $rows->sum('available_cartons') * $product->carton_qty,
            'warehouses' => $rows->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'city' => $row->city,
                'governorate' => $row->governorate,
                'available_cartons' => (int) $row->available_cartons,
                'available_base_units' => (int) $row->available_cartons * $product->carton_qty,
                'reserved_cartons' => (int) $row->reserved_cartons,
                'batches_count' => (int) $row->batches_count,
                'nearest_expiry' => substr((string) $row->nearest_expiry, 0, 10),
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
