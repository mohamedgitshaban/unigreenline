<?php

namespace Modules\Accounting\Tests\Unit;

use Modules\Accounting\Support\LegacyJournalDescriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every sentence the system used to write into the ledger is recognised, with the values it carries.
 */
class LegacyJournalDescriptionsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $params
     */
    #[DataProvider('sentences')]
    public function test_an_old_sentence_is_recognised_with_its_key_and_values(string $sentence, ?string $refType, string $key, array $params): void
    {
        $label = LegacyJournalDescriptions::label($sentence, $refType, 'DOC-1', fn (string $kind, string $id): string => "{$kind}-number-of-{$id}");

        $this->assertNotNull($label, "Not recognised: {$sentence}");
        $this->assertSame("accounting.journal.{$key}", $label->key);
        $this->assertSame($refType, $label->refType);
        $this->assertEquals($params, $label->params);
    }

    public function test_a_sentence_of_the_wrong_kind_of_document_is_not_recognised(): void
    {
        $this->assertNull(LegacyJournalDescriptions::label('Void of invoice 01abc', 'collection', 'DOC-1', fn (string $kind, string $id): string => $id));
    }

    public function test_a_sentence_nobody_wrote_is_not_recognised(): void
    {
        $this->assertNull(LegacyJournalDescriptions::label('Adjusted by hand', 'invoice', 'DOC-1', fn (string $kind, string $id): string => $id));
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string, 3: array<string, mixed>}>
     */
    public static function sentences(): array
    {
        return [
            'cost of goods sold' => ['Cost of goods sold for sales order 01order', 'sales_order', 'cost_of_goods_sold', ['order' => 'sales_order-number-of-01order']],
            'cost of goods sold, imported' => ['Cost of goods sold for imported invoice INV 7', 'sales_order', 'cost_of_goods_sold_imported', ['invoice' => 'INV 7']],
            'cancelled delivery' => ['Cancelled delivery: reversal of cost of goods sold for sales order SO00001', 'sales_order', 'cost_of_goods_sold_cancelled', ['order' => 'sales_order-number-of-SO00001']],
            'invoice issued' => ['Invoice for sales order 01order', 'invoice', 'invoice_issued', ['invoice' => 'DOC-1', 'order' => 'sales_order-number-of-01order']],
            'collection' => ['Collection for invoice 01invoice', 'collection', 'collection_received', ['collection' => 'DOC-1', 'invoice' => 'invoice-number-of-01invoice']],
            'void' => ['Void of invoice 01invoice', 'invoice', 'invoice_voided', ['invoice' => 'DOC-1']],
            'sales return' => ['Sales Return 01return', 'return', 'sales_return', ['return' => 'DOC-1']],
            'purchase return' => ['Purchase Return 01return', 'return', 'purchase_return', ['return' => 'DOC-1']],
            'customer credit' => ['Customer credit from Nile Clinic', 'customer_credit', 'customer_credit_received', ['customer' => 'Nile Clinic']],
            'imported invoice' => ['Imported invoice 01invoice', 'invoice', 'imported_invoice', ['invoice' => 'DOC-1']],
            'imported payment' => ['Imported payment on invoice 01invoice', 'invoice', 'imported_payment', ['invoice' => 'DOC-1']],
            'goods receipt' => ['Goods receipt for purchase order 01po', 'purchase_order', 'goods_receipt', ['order' => 'DOC-1']],
            'supplier payment' => ['Payment to supplier Interpharma', 'supplier_payment', 'supplier_payment', ['supplier' => 'Interpharma']],
            'imported purchase order' => ['Production order MO-0114-505 (imported, booked as opening balance)', 'purchase_order', 'imported_purchase_order', ['order' => 'MO-0114-505']],
            'manual goods receipt' => ['Manual goods receipt, batch OPEN-1', 'stock_batch', 'goods_receipt_manual', ['batch' => 'OPEN-1']],
            'opening stock' => ['Opening stock, batch OB-1', 'stock_batch', 'opening_stock', ['batch' => 'OB-1']],
            'expense' => ['Expense 01expense: Office rent', 'expense', 'expense_approved', ['category' => 'Office rent']],
            'payroll' => ['Payroll 2026-09', 'payroll_run', 'payroll_approved', ['period' => '2026-09']],
            'payroll paid' => ['Payroll 2026-09 paid', 'payroll_run', 'payroll_paid', ['period' => '2026-09']],
            'stock write-off' => ['Stock write-off (damaged) 01recap', 'recap', 'recap_write_off', ['reason' => ['term' => 'recap.reasons.damaged', 'default' => 'damaged']]],
            'materials issued' => ['Materials issued to MO00001', 'production_order', 'materials_issued', ['order' => 'DOC-1']],
            'production scrap' => ['Production scrap on MO00001', 'production_order', 'production_scrap', ['order' => 'DOC-1']],
            'operation' => ['Operation Mixing on a line on MO00001', 'production_order', 'operation_cost', ['order' => 'DOC-1', 'operation' => 'Mixing on a line']],
            'finished goods' => ['Finished goods received from MO00001', 'production_order', 'finished_goods_received', ['order' => 'DOC-1']],
            'variance' => ['Manufacturing variance on MO00001', 'production_order', 'manufacturing_variance', ['order' => 'DOC-1']],
            'loan received' => ['Loan received LN00001 Bank loan', 'loan', 'loan_received', ['number' => 'LN00001', 'name' => 'Bank loan']],
            'loan granted' => ['Loan granted LN00002 Staff advance', 'loan', 'loan_granted', ['number' => 'LN00002', 'name' => 'Staff advance']],
            'instalment' => ['Instalment 3 of loan LN00001', 'loan', 'loan_instalment_paid', ['sequence' => 3, 'number' => 'LN00001']],
            'early payoff' => ['Early payoff of loan LN00001', 'loan', 'loan_early_payoff', ['number' => 'LN00001']],
            'early repayment' => ['Early repayment on loan LN00001', 'loan', 'loan_early_repayment', ['number' => 'LN00001']],
            'asset acquisition' => ['Acquisition of asset FA00001 Centrifuge', 'fixed_asset', 'asset_acquisition', ['number' => 'FA00001', 'name' => 'Centrifuge']],
            'asset sale' => ['Sale of asset FA00001 Centrifuge', 'fixed_asset', 'asset_sale', ['number' => 'FA00001', 'name' => 'Centrifuge']],
            'asset disposal' => ['Disposal of asset FA00002 Old press', 'fixed_asset', 'asset_disposal', ['number' => 'FA00002', 'name' => 'Old press']],
            'depreciation' => ['Depreciation of FA00001 Centrifuge to 2026-10-31', 'fixed_asset', 'asset_depreciation', ['number' => 'FA00001', 'name' => 'Centrifuge', 'date' => '2026-10-31']],
            'reversal' => ['Reversal of: Capital introduced', null, 'reversal_of', ['description' => 'Capital introduced']],
        ];
    }
}
