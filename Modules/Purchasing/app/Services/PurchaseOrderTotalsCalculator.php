<?php

namespace Modules\Purchasing\Services;

use Modules\Inventory\Models\Product;
use Modules\Inventory\Services\UnitConverter;
use Modules\Inventory\Support\BatchQuantity;

/**
 * Line totals, tax and PO totals — shared by create and update so an edited
 * PO is priced exactly like a new one. Tax comes from each product's tax_pct.
 */
class PurchaseOrderTotalsCalculator
{
    public function __construct(private readonly UnitConverter $units) {}

    /**
     * A line is either in cartons (`qty_cartons`, `cost_per_carton`) or in one of
     * the product's packaging units (`unit_id`, `qty`, `cost_per_unit`), in which
     * case it's converted to whole cartons and the loose packs left over (`qty_packs`) — the line total
     * stays qty × cost_per_unit. A carton-priced line that already has loose packs (an order being priced
     * later) counts them at a carton's cost pro rata.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{lines: array<int, array{product_id: string, qty_cartons: int, qty_packs: int, cost_per_carton: float, total: float, tax: float}>, priced: bool, subtotal: float, tax_amount: float, total: float}
     */
    public function calculate(array $lines): array
    {
        $products = Product::query()->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');

        $computedLines = array_map(function (array $line, int $index) use ($products) {
            $product = $products[$line['product_id']];
            $line = $this->normalize($line, $product, $index);
            $line['cost_per_carton'] ??= 0;
            $line['qty_packs'] ??= 0;
            $total = $line['total'] ?? round(($line['qty_cartons'] + $line['qty_packs'] / max(1, $product->carton_qty)) * $line['cost_per_carton'], 2);
            $tax = round($total * (float) $product->tax_pct / 100, 2);

            return [...$line, 'total' => $total, 'tax' => $tax];
        }, $lines, array_keys($lines));

        $subtotal = round(array_sum(array_column($computedLines, 'total')), 2);
        $taxAmount = round(array_sum(array_column($computedLines, 'tax')), 2);

        return [
            'lines' => $computedLines,
            // False when any line came without a cost — the order then waits for an administrator to price it.
            'priced' => ! in_array(false, array_map(fn (array $line) => $this->hasCost($line), $lines), true),
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total' => round($subtotal + $taxAmount, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $line  A raw (un-normalized) request line.
     */
    private function hasCost(array $line): bool
    {
        return ($line['unit_id'] ?? null) !== null
            ? ($line['cost_per_unit'] ?? null) !== null
            : ($line['cost_per_carton'] ?? null) !== null;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function normalize(array $line, Product $product, int $index): array
    {
        if (empty($line['unit_id'])) {
            return $line;
        }

        $counted = $this->units->toCartonsAndPacks($product, (int) $line['qty'], $line['unit_id'], "lines.{$index}.qty");
        $totalPacks = BatchQuantity::total($counted['cartons'], $counted['packs'], $product->carton_qty);
        $total = round($line['qty'] * ($line['cost_per_unit'] ?? 0), 2);

        return [
            'product_id' => $line['product_id'],
            'batch_no' => $line['batch_no'] ?? null,
            'unit_id' => $line['unit_id'],
            'unit_qty' => (int) $line['qty'],
            'cost_per_unit' => $line['cost_per_unit'] ?? null,
            'qty_cartons' => $counted['cartons'],
            'qty_packs' => $counted['packs'],
            // What a whole carton of this order's stock costs: the line's total spread over its packs.
            'cost_per_carton' => round($total * $product->carton_qty / $totalPacks, 2),
            'total' => $total,
        ];
    }
}
