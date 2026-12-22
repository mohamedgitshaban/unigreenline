<?php

namespace Modules\Accounting\Support;

use Closure;

/**
 * The sentences journal entries were given before they kept a language key, each mapped to the key and values it
 * would be posted with today. Used once, by `accounting:backfill-journal-references`, to bring old entries up to
 * date; a sentence nobody wrote here is not recognised, and its entry is left as it was.
 *
 * Old sentences named some documents by id and others by number. A value that stands for a document is turned into
 * that document's number when the id can be found.
 */
final class LegacyJournalDescriptions
{
    /**
     * @param  string  $document  The number of the document the entry's `ref` points at (its id when it has none).
     * @param  Closure(string, string): string  $numberOf  The number of the document of this kind and this id, or the id when there is none.
     */
    public static function label(string $description, ?string $refType, string $document, Closure $numberOf): ?JournalLabel
    {
        foreach (self::patterns() as [$expression, $type, $key, $params]) {
            if ($type !== $refType || ! preg_match($expression, $description, $m)) {
                continue;
            }

            return new JournalLabel("accounting.journal.{$key}", $params($m, $document, $numberOf), $type);
        }

        return null;
    }

    /**
     * @return array<int, array{0: string, 1: ?string, 2: string, 3: Closure(array<int, string>, string, Closure): array<string, mixed>}>
     */
    private static function patterns(): array
    {
        return [
            // Sales
            ['/^Cost of goods sold for sales order (\S+)$/', 'sales_order', 'cost_of_goods_sold', fn ($m, $doc, $number) => ['order' => $number('sales_order', $m[1])]],
            ['/^Cost of goods sold for imported invoice (.+)$/s', 'sales_order', 'cost_of_goods_sold_imported', fn ($m) => ['invoice' => $m[1]]],
            ['/^Cancelled delivery: reversal of cost of goods sold for sales order (\S+)$/', 'sales_order', 'cost_of_goods_sold_cancelled', fn ($m, $doc, $number) => ['order' => $number('sales_order', $m[1])]],
            ['/^Invoice for sales order (\S+)$/', 'invoice', 'invoice_issued', fn ($m, $doc, $number) => ['invoice' => $doc, 'order' => $number('sales_order', $m[1])]],
            ['/^Collection for invoice (\S+)$/', 'collection', 'collection_received', fn ($m, $doc, $number) => ['collection' => $doc, 'invoice' => $number('invoice', $m[1])]],
            ['/^Void of invoice \S+$/', 'invoice', 'invoice_voided', fn ($m, $doc) => ['invoice' => $doc]],
            ['/^Sales Return \S+$/', 'return', 'sales_return', fn ($m, $doc) => ['return' => $doc]],
            ['/^Purchase Return \S+$/', 'return', 'purchase_return', fn ($m, $doc) => ['return' => $doc]],
            ['/^Customer credit from (.+)$/s', 'customer_credit', 'customer_credit_received', fn ($m) => ['customer' => $m[1]]],
            ['/^Imported invoice \S+$/', 'invoice', 'imported_invoice', fn ($m, $doc) => ['invoice' => $doc]],
            ['/^Imported payment on invoice \S+$/', 'invoice', 'imported_payment', fn ($m, $doc) => ['invoice' => $doc]],
            // Purchasing and inventory
            ['/^Goods receipt for purchase order \S+$/', 'purchase_order', 'goods_receipt', fn ($m, $doc) => ['order' => $doc]],
            ['/^Payment to supplier (.+)$/s', 'supplier_payment', 'supplier_payment', fn ($m) => ['supplier' => $m[1]]],
            ['/^Production order (.+) \(imported, booked as opening balance\)$/s', 'purchase_order', 'imported_purchase_order', fn ($m) => ['order' => $m[1]]],
            ['/^Manual goods receipt, batch (.+)$/s', 'stock_batch', 'goods_receipt_manual', fn ($m) => ['batch' => $m[1]]],
            ['/^Opening stock, batch (.+)$/s', 'stock_batch', 'opening_stock', fn ($m) => ['batch' => $m[1]]],
            // Expenses, payroll and write-offs
            ['/^Expense \S+: (.+)$/s', 'expense', 'expense_approved', fn ($m) => ['category' => $m[1]]],
            ['/^Payroll (\S+) paid$/', 'payroll_run', 'payroll_paid', fn ($m) => ['period' => $m[1]]],
            ['/^Payroll (\S+)$/', 'payroll_run', 'payroll_approved', fn ($m) => ['period' => $m[1]]],
            ['/^Stock write-off \((\w+)\) \S+$/', 'recap', 'recap_write_off', fn ($m) => ['reason' => ['term' => "recap.reasons.{$m[1]}", 'default' => $m[1]]]],
            // Manufacturing
            ['/^Materials issued to \S+$/', 'production_order', 'materials_issued', fn ($m, $doc) => ['order' => $doc]],
            ['/^Production scrap on \S+$/', 'production_order', 'production_scrap', fn ($m, $doc) => ['order' => $doc]],
            ['/^Operation (.+) on \S+$/s', 'production_order', 'operation_cost', fn ($m, $doc) => ['order' => $doc, 'operation' => $m[1]]],
            ['/^Finished goods received from \S+$/', 'production_order', 'finished_goods_received', fn ($m, $doc) => ['order' => $doc]],
            ['/^Manufacturing variance on \S+$/', 'production_order', 'manufacturing_variance', fn ($m, $doc) => ['order' => $doc]],
            // Loans and fixed assets
            ['/^Loan received (\S+) (.+)$/s', 'loan', 'loan_received', fn ($m) => ['number' => $m[1], 'name' => $m[2]]],
            ['/^Loan granted (\S+) (.+)$/s', 'loan', 'loan_granted', fn ($m) => ['number' => $m[1], 'name' => $m[2]]],
            ['/^Instalment (\d+) of loan (\S+)$/', 'loan', 'loan_instalment_paid', fn ($m) => ['sequence' => (int) $m[1], 'number' => $m[2]]],
            ['/^Early payoff of loan (\S+)$/', 'loan', 'loan_early_payoff', fn ($m) => ['number' => $m[1]]],
            ['/^Early repayment on loan (\S+)$/', 'loan', 'loan_early_repayment', fn ($m) => ['number' => $m[1]]],
            ['/^Acquisition of asset (\S+) (.+)$/s', 'fixed_asset', 'asset_acquisition', fn ($m) => ['number' => $m[1], 'name' => $m[2]]],
            ['/^Sale of asset (\S+) (.+)$/s', 'fixed_asset', 'asset_sale', fn ($m) => ['number' => $m[1], 'name' => $m[2]]],
            ['/^Disposal of asset (\S+) (.+)$/s', 'fixed_asset', 'asset_disposal', fn ($m) => ['number' => $m[1], 'name' => $m[2]]],
            ['/^Depreciation of (\S+) (.+) to (\d{4}-\d{2}-\d{2})$/s', 'fixed_asset', 'asset_depreciation', fn ($m) => ['number' => $m[1], 'name' => $m[2], 'date' => $m[3]]],
            // Reversals of manual entries, which belong to no document
            ['/^Reversal of: (.*)$/s', null, 'reversal_of', fn ($m) => ['description' => $m[1]]],
        ];
    }
}
