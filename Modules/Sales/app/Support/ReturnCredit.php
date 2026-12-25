<?php

namespace Modules\Sales\Support;

use Illuminate\Support\Collection;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;

/**
 * What a return credits for the units that come back: the revenue they were invoiced at (price, line discount and
 * their share of the invoice discount) and the VAT charged on them, both taken from the order the invoice was issued
 * for rather than typed.
 *
 * The invoice's net revenue and its tax are first shared out over the lines, then each line's share over its packs,
 * always as running totals rounded to the cent: what a return credits is the running share of the packs returned so
 * far, less the share already credited. So any sequence of returns that ends with every pack back credits exactly
 * what the invoice billed, with no rounding left over on revenue (4100) or VAT (2300).
 */
class ReturnCredit
{
    /** @var array<string, float> */
    private array $revenue = [];

    /** @var array<string, float> */
    private array $tax = [];

    /**
     * @param  Collection<int, SalesOrderLine>  $lines  Every line of the order, in a stable order, each with its product loaded.
     */
    public function __construct(SalesOrder $order, Collection $lines)
    {
        $lines = $lines->sortBy('id')->values();
        $netRevenue = round((float) $order->subtotal - (float) $order->invoice_discount, 2);

        $this->revenue = $this->shareOut($netRevenue, $lines->mapWithKeys(fn (SalesOrderLine $line) => [$line->id => (float) $line->subtotal])->all());
        // The VAT each line would carry at its product's rate, scaled to the tax the order really recorded.
        $this->tax = $this->shareOut(
            round((float) $order->tax_amount, 2),
            $lines->mapWithKeys(fn (SalesOrderLine $line) => [$line->id => round((float) $line->subtotal * (float) $line->product->tax_pct / 100, 2)])->all(),
        );
    }

    /**
     * @param  int  $returnedPacks  Packs of the line already credited by earlier returns.
     * @param  int  $packs  Packs coming back now.
     * @param  int  $linePacks  Packs the line was sold in all.
     * @return array{amount: float, tax: float}
     */
    public function forPacks(SalesOrderLine $line, int $returnedPacks, int $packs, int $linePacks): array
    {
        return [
            'amount' => $this->slice($this->revenue[$line->id] ?? 0.0, $returnedPacks, $packs, $linePacks),
            'tax' => $this->slice($this->tax[$line->id] ?? 0.0, $returnedPacks, $packs, $linePacks),
        ];
    }

    private function slice(float $share, int $returnedPacks, int $packs, int $linePacks): float
    {
        if ($linePacks <= 0) {
            return 0.0;
        }

        return round(round($share * ($returnedPacks + $packs) / $linePacks, 2) - round($share * $returnedPacks / $linePacks, 2), 2);
    }

    /**
     * Splits `$total` over the weights in proportion, as running totals rounded to the cent, so the parts add up to
     * the total exactly.
     *
     * @param  array<string, float>  $weights
     * @return array<string, float>
     */
    private function shareOut(float $total, array $weights): array
    {
        $weightSum = array_sum($weights);
        $shares = [];
        $running = 0.0;
        $previous = 0.0;

        foreach ($weights as $id => $weight) {
            $running += $weight;
            $cumulative = $weightSum > 0 ? round($running * $total / $weightSum, 2) : 0.0;
            $shares[$id] = round($cumulative - $previous, 2);
            $previous = $cumulative;
        }

        return $shares;
    }
}
