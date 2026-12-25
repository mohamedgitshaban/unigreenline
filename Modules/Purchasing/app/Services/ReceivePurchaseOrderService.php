<?php

namespace Modules\Purchasing\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Models\TenantSetting;
use Modules\Core\Services\AuditLogService;
use Modules\Core\Support\BusinessDate;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Services\GoodsReceiptService;
use Modules\Inventory\Services\UnitConverter;
use Modules\Inventory\Support\StockMovementContext;
use Modules\Purchasing\Exceptions\IncompleteReceiptException;
use Modules\Purchasing\Exceptions\PurchaseOrderAlreadyReceivedException;
use Modules\Purchasing\Exceptions\PurchaseOrderNotPricedException;
use Modules\Purchasing\Models\PurchaseOrder;

/**
 * Receives a purchase order (spec §5.2): for each line, adds stock via the
 * same product+warehouse+batch_no create-or-topup logic as manual GRN — a
 * real expiry date is required per line, never fabricated. Idempotent via
 * stock_added; a second call is rejected rather than silently re-processed,
 * so the caller knows their receipt data wasn't applied twice.
 *
 * Posts Dr Inventory (net of tax) + Dr VAT Receivable (tax) / Cr Accounts Payable (total).
 */
class ReceivePurchaseOrderService
{
    public function __construct(
        private readonly GoodsReceiptService $goodsReceipt,
        private readonly UnitConverter $units,
        private readonly JournalPostingService $journalPosting,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * @param  array<int, array{line_id: string, batch_no?: ?string, exp_date: string, mfg_date?: ?string, rcv_date?: ?string}>  $receipts  A line's batch is the one typed here, else the one it was ordered with.
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     * @param  array{invoice_no?: string, invoice_date?: ?string, amount?: ?string, file_path?: ?string}|null  $invoiceData  The supplier's invoice.
     * @param  array<int, array{product_id: string, unit_id?: ?string, qty: int, batch_no: string, exp_date: string, mfg_date?: ?string}>  $freeGifts  Bonus stock delivered with the order, added at zero cost.
     */
    public function receive(PurchaseOrder $po, array $receipts, array $actor = [], ?array $invoiceData = null, array $freeGifts = []): PurchaseOrder
    {
        if ($po->stock_added) {
            throw new PurchaseOrderAlreadyReceivedException;
        }

        if ($po->status === 'pending_pricing') {
            throw new PurchaseOrderNotPricedException;
        }

        $lines = $po->lines()->get()->keyBy('id');
        $receiptsByLine = collect($receipts)->keyBy('line_id');

        if ($lines->keys()->diff($receiptsByLine->keys())->isNotEmpty() || $receiptsByLine->keys()->diff($lines->keys())->isNotEmpty()) {
            throw new IncompleteReceiptException;
        }

        foreach (array_values($receipts) as $index => $receipt) {
            if (blank($receipt['batch_no'] ?? null) && blank($lines[$receipt['line_id']]->batch_no)) {
                throw ValidationException::withMessages(["receipts.{$index}.batch_no" => __('purchasing.validation.batch_no_required')]);
            }
        }

        $this->assertSupplierInvoiceMatches($po, $invoiceData);

        return StockMovementContext::run(['type' => 'purchase_receipt', 'reference_type' => 'purchase_order', 'reference_id' => $po->id, 'user_id' => $actor['actor_id'] ?? null], fn () => DB::transaction(function () use ($po, $lines, $receipts, $receiptsByLine, $actor, $invoiceData, $freeGifts) {
            foreach ($lines as $line) {
                $receipt = $receiptsByLine[$line->id];

                try {
                    $this->goodsReceipt->receive([
                        'tenant_id' => $po->tenant_id,
                        'product_id' => $line->product_id,
                        'warehouse_id' => $po->warehouse_id,
                        'batch_no' => $receipt['batch_no'] ?? $line->batch_no,
                        'qty_cartons' => $line->qty_cartons,
                        'qty_packs' => $line->qty_packs,
                        'cost_per_carton' => (float) $line->cost_per_carton,
                        'exp_date' => $receipt['exp_date'],
                        'mfg_date' => $receipt['mfg_date'] ?? null,
                        'rcv_date' => $receipt['rcv_date'] ?? null,
                    ]);
                } catch (ValidationException $exception) {
                    // The cost on the line is not something typed on the receipt: point at the batch it clashes with.
                    if (! isset($exception->errors()['cost_per_carton'])) {
                        throw $exception;
                    }

                    $index = collect($receipts)->values()->search(fn (array $row) => $row['line_id'] === $line->id);

                    throw ValidationException::withMessages(["receipts.{$index}.batch_no" => $exception->errors()['cost_per_carton'][0]]);
                }
            }

            foreach ($freeGifts as $index => $gift) {
                $product = Product::query()->where('tenant_id', $po->tenant_id)->findOrFail($gift['product_id']);
                $counted = empty($gift['unit_id'])
                    ? ['cartons' => (int) $gift['qty'], 'packs' => 0]
                    : $this->units->toCartonsAndPacks($product, (int) $gift['qty'], $gift['unit_id'], "free_gifts.{$index}.qty");

                $this->goodsReceipt->receive([
                    'tenant_id' => $po->tenant_id,
                    'product_id' => $product->id,
                    'warehouse_id' => $po->warehouse_id,
                    'batch_no' => $gift['batch_no'],
                    'qty_cartons' => $counted['cartons'],
                    'qty_packs' => $counted['packs'],
                    'cost_per_carton' => 0,
                    'exp_date' => $gift['exp_date'],
                    'mfg_date' => $gift['mfg_date'] ?? null,
                    'is_free_gift' => true,
                    'source_po_id' => $po->id,
                ]);
            }

            $po->update([
                'stock_added' => true,
                'status' => 'received',
                'received_date' => BusinessDate::todayString(),
                'supplier_invoice_no' => $invoiceData['invoice_no'] ?? null,
                'supplier_invoice_date' => $invoiceData['invoice_date'] ?? null,
                'supplier_invoice_amount' => $invoiceData['amount'] ?? null,
                'supplier_invoice_path' => $invoiceData['file_path'] ?? null,
            ]);

            $po->supplier()->decrement('balance', $po->total);

            $this->journalPosting->post(
                $po->tenant_id,
                $po->id,
                new JournalLabel('accounting.journal.goods_receipt', ['order' => $po->po_number ?? $po->id], 'purchase_order'),
                // Stock is booked at its cost (the batches carry cost per carton excluding tax) and the
                // tax paid to the supplier goes to the VAT Receivable (input VAT) account, to be
                // offset against VAT Payable — not buried in the inventory value.
                array_values(array_filter([
                    ['account_code' => '1300', 'debit' => round((float) $po->total - (float) $po->tax_amount, 2)],
                    ['account_code' => '1400', 'debit' => (float) $po->tax_amount],
                    ['account_code' => '2100', 'credit' => (float) $po->total],
                ], fn (array $line) => ($line['debit'] ?? 0) > 0 || ($line['credit'] ?? 0) > 0)),
                $actor['actor_id'] ?? null,
            );

            $this->auditLog->record([
                'module' => 'purchasing',
                'entity_type' => 'PurchaseOrder',
                'entity_id' => $po->id,
                'operation' => 'APPROVE',
                'user_id' => $actor['actor_id'] ?? null,
                'user_name' => $actor['actor_name'] ?? null,
                'tenant_id' => $po->tenant_id,
                'warehouse_id' => $po->warehouse_id,
                'new_values' => ['status' => 'received'] + ($freeGifts === [] ? [] : ['free_gifts' => count($freeGifts)]),
                'ip_address' => $actor['ip_address'] ?? null,
            ]);

            return $po->fresh(['lines']);
        }));
    }

    /**
     * The supplier's invoice has to be for what was ordered (within the company's tolerance, 0 unless it set one) and
     * not one already booked on another order from the same supplier. Checked before anything is received, so a
     * mistyped amount cannot reach stock or the books.
     *
     * @param  array{invoice_no?: string, invoice_date?: ?string, amount?: ?string, file_path?: ?string}|null  $invoiceData
     */
    private function assertSupplierInvoiceMatches(PurchaseOrder $po, ?array $invoiceData): void
    {
        $amount = $invoiceData['amount'] ?? null;

        if ($amount !== null && $amount !== '') {
            $tolerancePct = (float) TenantSetting::forTenant($po->tenant_id)->supplier_invoice_tolerance_pct;
            $totalCents = (int) round((float) $po->total * 100);
            $allowedCents = (int) round($totalCents * $tolerancePct / 100);

            if (abs((int) round((float) $amount * 100) - $totalCents) > $allowedCents) {
                $replace = ['amount' => number_format((float) $amount, 2), 'total' => number_format((float) $po->total, 2), 'pct' => rtrim(rtrim(number_format($tolerancePct, 2, '.', ''), '0'), '.')];

                throw ValidationException::withMessages([
                    'invoice_data.amount' => __($tolerancePct > 0 ? 'purchasing.validation.invoice_amount_outside_tolerance' : 'purchasing.validation.invoice_amount_mismatch', $replace),
                ]);
            }
        }

        $invoiceNo = $invoiceData['invoice_no'] ?? null;

        if (filled($invoiceNo) && PurchaseOrder::query()
            ->where('tenant_id', $po->tenant_id)
            ->where('supplier_id', $po->supplier_id)
            ->where('supplier_invoice_no', $invoiceNo)
            ->whereKeyNot($po->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'invoice_data.invoice_no' => __('purchasing.validation.invoice_already_booked', ['invoice' => $invoiceNo, 'supplier' => $po->supplier?->name]),
            ]);
        }
    }
}
