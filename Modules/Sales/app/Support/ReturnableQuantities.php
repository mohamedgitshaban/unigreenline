<?php

namespace Modules\Sales\Support;

use Illuminate\Support\Collection;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrderLine;

/**
 * How much of each invoice line can still come back: what was billed less what completed returns already took,
 * counted in the line's own unit. One query for any number of lines. A free-gift line has nothing to credit, so none
 * of it can be returned.
 */
class ReturnableQuantities
{
    /**
     * @param  Collection<int, SalesOrderLine>  $lines  Each with its product loaded.
     * @return array<string, int> Line id => units still returnable.
     */
    public function forLines(Collection $lines): array
    {
        $lines->loadMissing('product');
        $packs = $this->packsForLines($lines);

        return $lines->mapWithKeys(fn (SalesOrderLine $line) => [$line->id => intdiv($packs[$line->id], $this->packsPerUnit($line))])->all();
    }

    /**
     * The same, counted in packs (the product's smallest unit) so a return of loose packs from a line sold in
     * cartons is held to what is really left of it.
     *
     * @param  Collection<int, SalesOrderLine>  $lines  Each with its product loaded.
     * @return array<string, int> Line id => packs still returnable.
     */
    public function packsForLines(Collection $lines): array
    {
        $lines->loadMissing('product');

        $returned = ReturnRecord::query()
            ->whereIn('so_line_id', $lines->modelKeys())
            ->where('status', 'completed')
            ->get(['so_line_id', 'qty', 'unit'])
            ->groupBy('so_line_id');

        $remaining = [];

        foreach ($lines as $line) {
            if ($line->is_gift) {
                $remaining[$line->id] = 0;

                continue;
            }

            $returnedPacks = (int) ($returned->get($line->id) ?? collect())
                ->sum(fn (ReturnRecord $return) => $return->qty * ($return->unit === 'Carton' ? $line->product->carton_qty : 1));

            $remaining[$line->id] = max(0, $line->qty * $this->packsPerUnit($line) - $returnedPacks);
        }

        return $remaining;
    }

    /**
     * Packs in one unit of the line: the unit's own size when it was sold in a packaging unit, else a carton's worth
     * for cartons and 1 for packs.
     */
    public function packsPerUnit(SalesOrderLine $line): int
    {
        return $line->base_qty ?? ($line->unit === 'Carton' ? $line->product->carton_qty : 1);
    }
}
