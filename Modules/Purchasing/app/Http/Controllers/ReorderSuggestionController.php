<?php

namespace Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Controllers\Concerns\Exportable;
use Modules\Core\Http\Controllers\Concerns\Filterable;
use Modules\Inventory\Models\Product;
use Modules\Purchasing\Http\Resources\ReorderSuggestionResource;
use Modules\Purchasing\Services\ReorderSuggestionService;

class ReorderSuggestionController extends Controller
{
    use Exportable, Filterable;

    public function __construct(private readonly ReorderSuggestionService $suggestions) {}

    /**
     * The products to buy again (GET /reorder-suggestions): under their minimum stock, biggest gap first. `?warehouse_id=`
     * counts one warehouse's stock and orders only; `?search=` matches name, SKU and brand; `?filter[supplier_id]=` keeps
     * one supplier's products.
     */
    public function index(Request $request)
    {
        $tenantId = $request->user()->tenant_id;

        $filters = $request->validate([
            'warehouse_id' => ['sometimes', 'string', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
        ]);

        $query = $this->suggestions->query($tenantId, $filters['warehouse_id'] ?? null);

        $this->applyFilters($request, $query, ['name', 'sku', 'brand']);

        if ($export = $this->exportIfRequested(
            $request, $query,
            ['Product', 'SKU', 'Supplier', 'Lead time (days)', 'On hand', 'Minimum', 'On order', 'Suggested'],
            function (Product $product) {
                $row = ReorderSuggestionResource::make($product)->resolve();

                return [$row['product']['name'], $row['product']['sku'], $row['supplier']['name'] ?? null, $row['lead_time_days'], $row['on_hand_cartons'], $row['min_stock_cartons'], $row['on_order_cartons'], $row['suggested_cartons']];
            },
            'reorder-suggestions',
        )) {
            return $export;
        }

        return ReorderSuggestionResource::collection($query->paginate($request->integer('per_page', 15))->withQueryString());
    }
}
