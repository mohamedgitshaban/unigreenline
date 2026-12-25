<?php

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Controllers\Concerns\Exportable;
use Modules\Core\Http\Controllers\Concerns\Filterable;
use Modules\Core\Http\Controllers\Concerns\ImportsSpreadsheets;
use Modules\Core\Http\Controllers\Concerns\ManagesRecords;
use Modules\Core\Http\Controllers\Concerns\ServesLookups;
use Modules\Core\Http\Controllers\Concerns\Sortable;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Inventory\Console\Commands\GenerateExpiryAlerts;
use Modules\Inventory\Http\Requests\StoreWarehouseOpeningStockRequest;
use Modules\Inventory\Http\Requests\StoreWarehouseRequest;
use Modules\Inventory\Http\Requests\UpdateWarehouseRequest;
use Modules\Inventory\Http\Resources\InventoryBatchResource;
use Modules\Inventory\Http\Resources\WarehouseResource;
use Modules\Inventory\Imports\WarehouseImport;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\ManualGoodsReceiptService;
use Modules\Inventory\Support\OldBatches;

class WarehouseController extends Controller
{
    use Exportable, Filterable, ImportsSpreadsheets, ManagesRecords, ServesLookups, Sortable;

    private const RELATIONS = [
        'manager',
        'manager.roles.permissions',
        'manager.permissions',
    ];

    public function __construct(private readonly AuditLogService $auditLog) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Warehouse::class);

        // A dropdown of where stock can be taken from lists every warehouse of the company, not only the user's own.
        if ($this->isLookupOnly($request)) {
            return $this->lookupResponse($request, Warehouse::query()->where('tenant_id', $request->user()->tenant_id));
        }

        $query = Warehouse::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->visibleTo($request->user());

        $query->with(self::RELATIONS)->withCount('batches');

        $this->applyFilters($request, $query, ['name', 'city', 'governorate', 'address', 'manager_name', 'phone']);

        $this->applySorting($request, $query);

        if ($export = $this->exportIfRequested(
            $request, $query,
            ['ID', 'Name', 'City', 'Governorate', 'Temperature', 'Capacity', 'Status', 'Stock Value'],
            fn (Warehouse $w) => [$w->id, $w->name, $w->city, $w->governorate, $w->temperature, $w->capacity, $w->status, $w->stock_value],
            'warehouses',
        )) {
            return $export;
        }

        $warehouses = $query->paginate($request->integer('per_page', 15))->withQueryString();

        return WarehouseResource::collection($warehouses);
    }

    public function show(Request $request, string $id)
    {
        $warehouse = $this->findForTenant($request, $id);

        $this->authorize('view', $warehouse);

        return new WarehouseResource($warehouse);
    }

    /**
     * The warehouse's batches as their own paginated list.
     */
    public function batches(Request $request, string $id, OldBatches $oldBatches)
    {
        $warehouse = Warehouse::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $warehouse);

        $query = $warehouse->batches()->getQuery()->with([
            'product',
            'product.category',
            'product.supplier',
        ]);

        $this->applyFilters($request, $query, ['batch_no', 'product.name', 'product.sku']);

        // The batches behind the warehouse overview's alert figures.
        $validated = $request->validate([
            'alert' => ['sometimes', Rule::in(['expired', 'expiring', 'low_stock'])],
            // Only batches that still hold something: whole cartons or loose packs (a filter on qty_cartons misses the latter).
            'in_stock' => ['sometimes', 'boolean'],
        ]);
        $alert = $validated['alert'] ?? null;

        if ($request->boolean('in_stock')) {
            $query->inStock();
        }

        if ($alert !== null) {
            $query->where('inventory_batches.qty_cartons', '>', 0);

            match ($alert) {
                'expired' => $query->whereDate('inventory_batches.exp_date', '<', today()),
                'expiring' => $query->whereDate('inventory_batches.exp_date', '>=', today())->whereDate('inventory_batches.exp_date', '<=', today()->addDays(GenerateExpiryAlerts::CRITICAL_EXPIRY_DAYS)),
                'low_stock' => $query->whereIn('inventory_batches.product_id', Product::query()
                    ->where('tenant_id', $warehouse->tenant_id)->where('min_stock_cartons', '>', 0)
                    ->whereRaw('coalesce((select sum(qty_cartons) from inventory_batches b where b.product_id = products.id and b.warehouse_id = ?), 0) <= min_stock_cartons', [$warehouse->id])
                    ->select('id')),
            };
        }

        $this->applySorting($request, $query);

        $batches = $query->paginate($request->integer('per_page', 10))->withQueryString();

        $old = $oldBatches->flags($batches->getCollection());
        $batches->getCollection()->each(fn (InventoryBatch $batch) => $batch->setAttribute('is_old_batch', $old[$batch->id]));

        return InventoryBatchResource::collection($batches);
    }

    public function store(StoreWarehouseRequest $request)
    {
        $data = $request->validated();
        $data['tenant_id'] = $request->user()->tenant_id;

        if (! empty($data['manager_id'])) {
            $data['manager_name'] = User::find($data['manager_id'])?->name;
        }

        $warehouse = Warehouse::create($data);

        if ($warehouse->manager_id) {
            $warehouse->users()->syncWithoutDetaching([$warehouse->manager_id]);
        }

        $this->auditLog->record([
            'module' => 'inventory',
            'entity_type' => 'Warehouse',
            'entity_id' => $warehouse->id,
            'operation' => 'INSERT',
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
            'tenant_id' => $request->user()->tenant_id,
            'new_values' => $warehouse->only(['name', 'city', 'status']),
            'ip_address' => $request->ip(),
        ]);

        return (new WarehouseResource($this->findForTenant($request, $warehouse->id)))->response()->setStatusCode(201);
    }

    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse)
    {
        $data = $request->validated();

        if (array_key_exists('manager_id', $data)) {
            $data['manager_name'] = $data['manager_id'] ? User::find($data['manager_id'])?->name : null;
        }

        $prevValues = $warehouse->only(array_keys($data));
        $warehouse->update($data);

        if (! empty($data['manager_id'])) {
            $warehouse->users()->syncWithoutDetaching([$data['manager_id']]);
        }

        $this->auditLog->record([
            'module' => 'inventory',
            'entity_type' => 'Warehouse',
            'entity_id' => $warehouse->id,
            'operation' => 'UPDATE',
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
            'tenant_id' => $request->user()->tenant_id,
            'prev_values' => $prevValues,
            'new_values' => $warehouse->only(array_keys($data)),
            'ip_address' => $request->ip(),
        ]);

        return new WarehouseResource($this->findForTenant($request, $warehouse->id));
    }

    private function findForTenant(Request $request, string $id): Warehouse
    {
        return Warehouse::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with(self::RELATIONS)
            ->withCount('batches')
            ->findOrFail($id);
    }

    public function destroy(Request $request, Warehouse $warehouse)
    {
        return $this->destroyRecord($request, $warehouse, 'inventory', 'Warehouse');
    }

    public function import(Request $request)
    {
        $this->authorize('create', Warehouse::class);

        return $this->runImport($request, new WarehouseImport($request->user()));
    }

    public function importTemplate(Request $request)
    {
        $this->authorize('create', Warehouse::class);

        return $this->templateResponse(new WarehouseImport($request->user()), 'warehouses');
    }

    /**
     * Enters the stock a warehouse starts with, batch by batch (POST /warehouses/{id}/opening-stock). Each line is
     * received like a manual goods receipt, with its value booked against Opening Balance Equity.
     */
    public function openingStock(StoreWarehouseOpeningStockRequest $request, string $id, ManualGoodsReceiptService $receipts)
    {
        $warehouse = Warehouse::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        abort_unless($warehouse->isVisibleTo($request->user()), 403);

        $batches = DB::transaction(fn () => collect($request->validated('items'))->map(fn (array $item) => $receipts->receive(
            $item + ['tenant_id' => $warehouse->tenant_id, 'warehouse_id' => $warehouse->id],
            ['actor_id' => $request->user()->id, 'actor_name' => $request->user()->name, 'ip_address' => $request->ip()],
            'opening_stock',
        ))->each->load('product'));

        return InventoryBatchResource::collection($batches)->response()->setStatusCode(201);
    }
}
