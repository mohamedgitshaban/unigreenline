<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Models\StockMovement;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Support\ReturnableQuantities;
use Modules\Sales\Support\ReturnCredit;

/**
 * A return made from an invoice: everything is worked out from the invoice itself, never typed. The credit is the
 * price the customer actually paid for those units (line price, line discount, a share of the invoice discount) plus
 * the VAT charged on them (see {@see ReturnCredit}). It is limited to what was billed minus what was already returned,
 * counted in packs, it reduces the invoice's balance and records the returned total on the invoice, and each returned
 * line becomes one return record.
 *
 * Two shapes reach it: the caller ticks the invoice's lines and how many of each come back (`handle()`, where
 * `return_all` ticks every line for whatever is still left of it), or names a product and a quantity in cartons or
 * packs, the way the plain returns form does (`handleProduct()`). Either way the invoice row is locked before anything
 * is counted, so two returns made at once cannot both take the same units.
 */
class ProcessInvoiceReturnService
{
    public function __construct(private readonly ProcessReturnService $returns, private readonly ReturnableQuantities $returnable) {}

    /**
     * Whether the invoice was issued for an order with lines, so a return can be held to what those lines sold.
     * An imported invoice has none and is credited by amount instead.
     */
    public function hasLines(Invoice $invoice): bool
    {
        return $invoice->salesOrder?->lines()->exists() ?? false;
    }

    /**
     * @param  array{type: string, restocked?: bool, reason?: ?string, return_date?: ?string, return_all?: bool, lines?: array<int, array{line_id: string, qty: int, batch_no?: ?string}>, actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $data
     * @return array<int, ReturnRecord>
     */
    public function handle(Invoice $invoice, array $data): array
    {
        $order = $this->orderOf($invoice);
        $restocked = (bool) ($data['restocked'] ?? false);

        return DB::transaction(function () use ($invoice, $order, $restocked, $data) {
            $this->lockInvoice($invoice);

            $orderLines = $order->lines()->with('product')->orderBy('id')->get()->keyBy('id');
            $remaining = $this->returnable->packsForLines($orderLines);
            $credit = new ReturnCredit($order, $orderLines);
            $requestedLines = ($data['return_all'] ?? false) ? $this->everythingLeft($orderLines, $remaining) : $data['lines'];
            $records = [];

            foreach ($requestedLines as $index => $requested) {
                /** @var SalesOrderLine|null $line */
                $line = $orderLines->get($requested['line_id']);

                if ($line === null) {
                    throw ValidationException::withMessages(["lines.{$index}.line_id" => __('sales.errors.line_not_on_invoice')]);
                }

                if ($line->is_gift) {
                    throw ValidationException::withMessages(["lines.{$index}.line_id" => __('sales.errors.gift_line_not_returnable')]);
                }

                $packsPerUnit = $this->returnable->packsPerUnit($line);
                $packs = $requested['qty'] * $packsPerUnit;

                if ($packs > $remaining[$line->id]) {
                    throw ValidationException::withMessages(["lines.{$index}.qty" => __('sales.errors.only_qty_returnable', ['qty' => intdiv($remaining[$line->id], $packsPerUnit)])]);
                }

                $amounts = $credit->forPacks($line, $line->qty * $packsPerUnit - $remaining[$line->id], $packs, $line->qty * $packsPerUnit);
                $remaining[$line->id] -= $packs;

                $inCartons = $packsPerUnit === $line->product->carton_qty;
                $warehouseId = $line->warehouse_id ?? $order->warehouse_id;

                $records[] = $this->returns->process([
                    'tenant_id' => $invoice->tenant_id,
                    'invoice_id' => $invoice->id,
                    'so_line_id' => $line->id,
                    'customer_id' => $invoice->customer_id,
                    'product_id' => $line->product_id,
                    'warehouse_id' => $warehouseId,
                    'batch_no' => $restocked ? $this->batchNo($requested['batch_no'] ?? null, $order, $line, $warehouseId, "lines.{$index}.batch_no") : null,
                    'type' => $data['type'],
                    'qty' => $inCartons ? $requested['qty'] : $packs,
                    'unit' => $inCartons ? 'Carton' : 'Pack',
                    'amount' => $amounts['amount'],
                    'tax_amount' => $amounts['tax'],
                    'restocked' => $restocked,
                    'reason' => $data['reason'] ?? null,
                    'return_date' => $data['return_date'] ?? null,
                    'apply_to_invoice' => true,
                    'actor_id' => $data['actor_id'] ?? null,
                    'actor_name' => $data['actor_name'] ?? null,
                    'ip_address' => $data['ip_address'] ?? null,
                ]);
            }

            return $records;
        });
    }

    /**
     * One product of the invoice coming back, in cartons or packs (the plain returns form's shape). The line is the
     * one named, or the only line of the product; the credit, its VAT and the stock that goes back are worked out
     * from that line whatever amount was typed.
     *
     * @param  array{type: string, product_id?: ?string, so_line_id?: ?string, warehouse_id?: ?string, batch_no?: ?string, qty: int, unit: string, restocked?: bool, reason?: ?string, return_date?: ?string, actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $data
     */
    public function handleProduct(Invoice $invoice, array $data): ReturnRecord
    {
        $order = $this->orderOf($invoice);
        $restocked = (bool) ($data['restocked'] ?? false);

        return DB::transaction(function () use ($invoice, $order, $restocked, $data) {
            $this->lockInvoice($invoice);

            $orderLines = $order->lines()->with('product')->orderBy('id')->get()->keyBy('id');
            $line = $this->lineOf($orderLines, $data['so_line_id'] ?? null, $data['product_id'] ?? null);

            $unitPacks = $data['unit'] === 'Carton' ? $line->product->carton_qty : 1;
            $packs = $data['qty'] * $unitPacks;
            $remaining = $this->returnable->packsForLines($orderLines)[$line->id];
            $linePacks = $line->qty * $this->returnable->packsPerUnit($line);

            if ($packs > $remaining) {
                throw ValidationException::withMessages(['qty' => __('sales.errors.only_qty_returnable', ['qty' => intdiv($remaining, $unitPacks)])]);
            }

            $amounts = (new ReturnCredit($order, $orderLines))->forPacks($line, $linePacks - $remaining, $packs, $linePacks);
            $warehouseId = $data['warehouse_id'] ?? $line->warehouse_id ?? $order->warehouse_id;

            return $this->returns->process([
                'tenant_id' => $invoice->tenant_id,
                'invoice_id' => $invoice->id,
                'so_line_id' => $line->id,
                'customer_id' => $invoice->customer_id,
                'product_id' => $line->product_id,
                'warehouse_id' => $warehouseId,
                'batch_no' => $restocked ? $this->batchNo($data['batch_no'] ?? null, $order, $line, $warehouseId, 'batch_no') : ($data['batch_no'] ?? null),
                'type' => $data['type'],
                'qty' => $data['qty'],
                'unit' => $data['unit'],
                'amount' => $amounts['amount'],
                'tax_amount' => $amounts['tax'],
                'restocked' => $restocked,
                'reason' => $data['reason'] ?? null,
                'return_date' => $data['return_date'] ?? null,
                'apply_to_invoice' => true,
                'actor_id' => $data['actor_id'] ?? null,
                'actor_name' => $data['actor_name'] ?? null,
                'ip_address' => $data['ip_address'] ?? null,
            ]);
        });
    }

    private function orderOf(Invoice $invoice): SalesOrder
    {
        if ($invoice->status === 'void') {
            throw ValidationException::withMessages(['invoice' => __('sales.errors.void_invoice_returns')]);
        }

        return $invoice->salesOrder ?? throw ValidationException::withMessages(['invoice' => __('sales.errors.invoice_without_lines')]);
    }

    /**
     * Takes the invoice's row for the rest of the transaction, so what has been returned so far is counted only
     * after every return made at the same moment has finished.
     */
    private function lockInvoice(Invoice $invoice): void
    {
        $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

        if ($locked->status === 'void') {
            throw ValidationException::withMessages(['invoice' => __('sales.errors.void_invoice_returns')]);
        }
    }

    /**
     * The invoice line a product return is made against: the one named, else the only paid line of the product.
     *
     * @param  Collection<string, SalesOrderLine>  $orderLines
     */
    private function lineOf(Collection $orderLines, ?string $lineId, ?string $productId): SalesOrderLine
    {
        if ($lineId !== null) {
            /** @var SalesOrderLine|null $line */
            $line = $orderLines->get($lineId);

            if ($line === null) {
                throw ValidationException::withMessages(['so_line_id' => __('sales.errors.line_not_on_invoice')]);
            }

            if ($productId !== null && $productId !== $line->product_id) {
                throw ValidationException::withMessages(['product_id' => __('sales.errors.return_product_not_on_invoice')]);
            }

            if ($line->is_gift) {
                throw ValidationException::withMessages(['so_line_id' => __('sales.errors.gift_line_not_returnable')]);
            }

            return $line;
        }

        if ($productId === null) {
            throw ValidationException::withMessages(['product_id' => __('sales.errors.return_product_required')]);
        }

        $matches = $orderLines->filter(fn (SalesOrderLine $line) => $line->product_id === $productId && ! $line->is_gift)->values();

        if ($matches->isEmpty()) {
            throw ValidationException::withMessages(['product_id' => __('sales.errors.return_product_not_on_invoice')]);
        }

        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['so_line_id' => __('sales.errors.return_line_required')]);
        }

        return $matches->first();
    }

    /**
     * Every line with something left to return, each for all that is left of it.
     *
     * @param  Collection<string, SalesOrderLine>  $orderLines
     * @param  array<string, int>  $remaining  Packs left per line.
     * @return array<int, array{line_id: string, qty: int}>
     */
    private function everythingLeft(Collection $orderLines, array $remaining): array
    {
        $lines = $orderLines
            ->map(fn (SalesOrderLine $line) => ['line' => $line, 'qty' => $line->is_gift ? 0 : intdiv($remaining[$line->id], $this->returnable->packsPerUnit($line))])
            ->filter(fn (array $left) => $left['qty'] > 0)
            ->map(fn (array $left) => ['line_id' => $left['line']->id, 'qty' => $left['qty']])
            ->values()
            ->all();

        if ($lines === []) {
            throw ValidationException::withMessages(['invoice' => __('sales.errors.nothing_left_to_return')]);
        }

        return $lines;
    }

    /**
     * The batch the goods go back into: the one named, which must be one the order took this product from, otherwise
     * the first batch the order took it from. An order with no stock movements on record cannot say, so a named
     * batch is taken as it is.
     */
    private function batchNo(?string $requested, SalesOrder $order, SalesOrderLine $line, string $warehouseId, string $field): string
    {
        $sold = StockMovement::query()
            ->where('reference_type', 'sales_order')->where('reference_id', $order->id)->where('type', 'sale')
            ->where('product_id', $line->product_id)->where('warehouse_id', $warehouseId)->where('is_free_gift', false)
            ->orderBy('id')->pluck('batch_no')->unique()->values();

        if ($requested !== null) {
            if ($sold->isNotEmpty() && ! $sold->contains($requested)) {
                throw ValidationException::withMessages([$field => __('sales.errors.return_batch_not_on_invoice')]);
            }

            return $requested;
        }

        if ($sold->isEmpty()) {
            throw ValidationException::withMessages([$field => __('sales.errors.return_batch_required')]);
        }

        return $sold->first();
    }
}
