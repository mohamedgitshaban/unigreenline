<?php

namespace Modules\Manufacturing\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Support\BusinessDate;
use Modules\Manufacturing\Exceptions\ManufacturingRuleException;
use Modules\Manufacturing\Models\MrpSuggestion;
use Modules\Manufacturing\Models\ProductionOrder;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Services\CreatePurchaseOrderService;

/**
 * Turns proposals into real documents — only when a person asks. A manufacturing suggestion becomes a
 * draft manufacturing order; purchase suggestions become draft purchase orders, one per supplier, through the
 * normal purchasing service (so a purchase order without costs waits to be priced, as every other does).
 */
class MrpConversionService
{
    public function __construct(
        private readonly ManageProductionOrderService $orders,
        private readonly CreatePurchaseOrderService $purchaseOrders,
        private readonly BomSelector $boms,
    ) {}

    /**
     * @param  array{actor_id?: string, actor_name?: string, ip_address?: ?string}  $actor
     */
    public function convertManufacture(MrpSuggestion $suggestion, array $actor): ProductionOrder
    {
        return DB::transaction(function () use ($suggestion, $actor) {
            $locked = $this->lockProposed($suggestion, 'manufacture');
            $bom = $this->boms->forProduct($locked->tenant_id, $locked->product_id)
                ?? throw new ManufacturingRuleException(__('manufacturing.errors.no_recipe_to_manufacture'));

            $order = $this->orders->create([
                'tenant_id' => $locked->tenant_id,
                'bom_id' => $bom->id,
                'warehouse_id' => $locked->warehouse_id,
                'qty_cartons' => $locked->qty_cartons,
                'planned_start' => $locked->start_date->toDateString(),
                'planned_finish' => $locked->due_date->toDateString(),
                'source_type' => 'mrp_suggestion',
                'source_id' => $locked->id,
                'created_by' => $actor['actor_id'] ?? null,
            ], $actor);

            $locked->update(['status' => 'converted', 'open_key' => null, 'converted_type' => 'production_order', 'converted_id' => $order->id]);

            return $order;
        });
    }

    /**
     * One draft purchase order per supplier covering the given suggestions.
     *
     * @param  array<int, string>  $suggestionIds
     * @param  array{actor_id?: string, actor_name?: string, ip_address?: ?string}  $actor
     * @return array<int, PurchaseOrder>
     */
    public function convertPurchases(string $tenantId, array $suggestionIds, array $actor): array
    {
        return DB::transaction(function () use ($tenantId, $suggestionIds, $actor) {
            $suggestions = MrpSuggestion::query()->where('tenant_id', $tenantId)->whereIn('id', $suggestionIds)->orderBy('id')->lockForUpdate()->with('product')->get();

            if ($suggestions->count() !== count(array_unique($suggestionIds))) {
                throw new ManufacturingRuleException(__('manufacturing.errors.suggestions_not_found'));
            }

            foreach ($suggestions as $suggestion) {
                if ($suggestion->type !== 'purchase' || ! $suggestion->isProposed()) {
                    throw new ManufacturingRuleException(__('manufacturing.errors.only_proposed_purchase'), ['suggestion_id' => $suggestion->id]);
                }
            }

            $withoutSupplier = $suggestions->filter(fn ($s) => ($s->supplier_id ?? $s->product->supplier_id) === null);

            if ($withoutSupplier->isNotEmpty()) {
                throw new ManufacturingRuleException(__('manufacturing.errors.products_without_supplier'), [
                    'products' => $withoutSupplier->map(fn ($s) => ['id' => $s->product_id, 'name' => $s->product->name])->values()->all(),
                ]);
            }

            $orders = [];

            foreach ($suggestions->groupBy(fn ($s) => ($s->supplier_id ?? $s->product->supplier_id).'|'.$s->warehouse_id) as $group) {
                $first = $group->first();

                $order = $this->purchaseOrders->create([
                    'tenant_id' => $tenantId,
                    'supplier_id' => $first->supplier_id ?? $first->product->supplier_id,
                    'warehouse_id' => $first->warehouse_id,
                    'created_by' => $actor['actor_id'] ?? null,
                    'order_date' => BusinessDate::todayString(),
                    'expected_date' => $group->min(fn ($s) => $s->due_date->toDateString()),
                    'notes' => 'Raised from planning run suggestions: '.$group->pluck('id')->implode(', '),
                    // No costs: the order waits for an administrator to price it, like any buyer's order.
                    'lines' => $group->groupBy('product_id')->map(fn ($rows, $productId) => ['product_id' => $productId, 'qty_cartons' => (int) $rows->sum('qty_cartons')])->values()->all(),
                ] + $actor);

                foreach ($group as $suggestion) {
                    $suggestion->update(['status' => 'converted', 'open_key' => null, 'converted_type' => 'purchase_order', 'converted_id' => $order->id]);
                }

                $orders[] = $order;
            }

            return $orders;
        });
    }

    public function dismiss(MrpSuggestion $suggestion): MrpSuggestion
    {
        return DB::transaction(function () use ($suggestion) {
            $locked = $this->lockProposed($suggestion, null);
            // Keeps its open key: while the same need remains, the next run leaves it dismissed.
            $locked->update(['status' => 'dismissed']);

            return $locked;
        });
    }

    private function lockProposed(MrpSuggestion $suggestion, ?string $type): MrpSuggestion
    {
        $locked = MrpSuggestion::query()->whereKey($suggestion->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isProposed()) {
            throw new ManufacturingRuleException(__('manufacturing.errors.suggestion_not_proposed', ['status' => $locked->status]));
        }

        if ($type !== null && $locked->type !== $type) {
            throw new ManufacturingRuleException(__('manufacturing.errors.suggestion_wrong_type', ['type' => $locked->type]));
        }

        return $locked;
    }
}
