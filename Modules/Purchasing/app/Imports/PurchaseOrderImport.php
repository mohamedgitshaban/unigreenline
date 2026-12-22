<?php

namespace Modules\Purchasing\Imports;

use Illuminate\Support\Carbon;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Exceptions\ImportRowException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\GoodsReceiptService;
use Modules\Inventory\Support\DefaultWarehouse;
use Modules\Inventory\Support\StockMovementContext;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\Supplier;

/**
 * Brings in orders that were already delivered: one row is one purchase order with one line, received in full on
 * its delivery date. Each becomes a received purchase order whose goods are in stock — a batch named after the
 * order number, in the order's warehouse (the default warehouse when the row names none), costed at the
 * row's cost per unit. Nothing is owed to the supplier afterwards: the value of the stock is booked against
 * Opening Balance Equity (Dr Inventory / Cr Opening Balance Equity), the way opening stock is, since the sheet
 * says nothing about what was paid. The product's supplier is set to the order's when it has none.
 *
 * The company's order number is the order's `po_number` (and is also kept in its notes, where earlier imports put it),
 * and is what makes importing the same file again skip what is already there. The batch is named by the Batch Number
 * column when the row has one, otherwise after the order.
 *
 * Also reads the company's production sheet (Po. Numer, supplier or manufacturer, Product Code, Cost Per Unit,
 * Total Quantity, Delivery date). A batch with no expiry date is given one {@see self::SHELF_LIFE_MONTHS} months
 * after delivery. A cost typed with a doubled point ("409..75") is read as 409.75.
 */
class PurchaseOrderImport extends ImportDefinition
{
    /** Shelf life assumed for a batch whose expiry the sheet does not give. */
    public const SHELF_LIFE_MONTHS = 24;

    public function sheetNames(): array
    {
        return ['Production 24, 25, 26', 'Purchase Orders'];
    }

    public function aliases(): array
    {
        return [
            'po_number' => 'number',
            'po_numer' => 'number',
            'supplier_or_manufacturer' => 'supplier',
            'total_quantity' => 'quantity',
        ];
    }

    public function prepare(array $rows, array $headings): array
    {
        $this->workbookFormat = in_array('po_numer', $headings, true);

        if (! $this->workbookFormat) {
            return $rows;
        }

        // The sheet's formulas run past its last order, leaving rows with nothing but a formula in them.
        $rows = array_filter($rows, fn (array $row) => isset($row['number']));

        foreach ($rows as $sheetRow => $row) {
            if (isset($row['cost_per_unit']) && ! is_numeric($row['cost_per_unit'])) {
                $row['cost_per_unit'] = preg_replace('/\.{2,}/', '.', $row['cost_per_unit']);
                $this->warn("Row {$sheetRow}: the cost of {$row['number']} was typed as an odd number and read as {$row['cost_per_unit']}.");
            }

            $rows[$sheetRow] = $row;
        }

        return $rows;
    }

    public function dateColumns(): array
    {
        return ['delivery_date', 'expiry_date'];
    }

    public function columns(): array
    {
        return ['PO Number', 'Supplier', 'Product Code', 'Quantity', 'Cost Per Unit', 'Delivery Date', 'Warehouse', 'Expiry Date', 'Batch Number', 'Notes'];
    }

    public function requiredColumns(): array
    {
        return ['PO Number', 'Supplier', 'Product Code', 'Quantity', 'Cost Per Unit', 'Delivery Date'];
    }

    public function exampleRow(): array
    {
        return ['MO-0114-505', 'Interpharma', 'IP-110894', 300, 109.27, '2024-06-08', 'Main Warehouse', '2026-06-08', 'MO-0114-505', ''];
    }

    public function rules(): array
    {
        return [
            'number' => ['required', 'string', 'max:40'],
            'supplier' => ['required', 'string'],
            'product_code' => ['required', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'min:1'],
            'cost_per_unit' => ['required', 'numeric', 'min:0'],
            'delivery_date' => ['required', 'date'],
            'warehouse' => ['nullable', 'string'],
            'expiry_date' => ['nullable', 'date', 'after:delivery_date'],
            'batch_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function persist(array $row, bool $updateExisting): string
    {
        $tenantId = $this->user->tenant_id;
        $note = "Production order {$row['number']}";

        $alreadyImported = PurchaseOrder::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('po_number', $row['number'])->orWhere('notes', $note)->orWhere('notes', 'like', "{$note}. %"))
            ->exists();

        if ($alreadyImported) {
            return 'skipped';
        }

        $supplier = Supplier::query()->where('tenant_id', $tenantId)->where('name', $row['supplier'])->first()
            ?? throw new ImportRowException('supplier', __('purchasing.import.no_supplier', ['name' => $row['supplier']]));

        $product = Product::query()->where('tenant_id', $tenantId)->where('sku', $row['product_code'])->first()
            ?? throw new ImportRowException('product_code', __('purchasing.import.no_product_with_code', ['code' => $row['product_code']]));

        $warehouseId = isset($row['warehouse'])
            ? (Warehouse::query()->where('tenant_id', $tenantId)->where('name', $row['warehouse'])->value('id')
                ?? throw new ImportRowException('warehouse', __('purchasing.import.no_warehouse', ['name' => $row['warehouse']])))
            : DefaultWarehouse::id($tenantId);

        $quantity = (int) $row['quantity'];
        $unitCost = round((float) $row['cost_per_unit'], 4);
        $cartonCost = round($unitCost, 2);
        $total = round($quantity * $unitCost, 2);
        $delivered = Carbon::parse($row['delivery_date']);
        $expires = isset($row['expiry_date']) ? Carbon::parse($row['expiry_date']) : $delivered->copy()->addMonths(self::SHELF_LIFE_MONTHS);

        // The batch is named by the sheet, else after the order, as before.
        $batchNo = $row['batch_number'] ?? $row['number'];

        if (InventoryBatch::query()->where('tenant_id', $tenantId)->where('warehouse_id', $warehouseId)->where('batch_no', $batchNo)->exists()) {
            throw new ImportRowException(isset($row['batch_number']) ? 'batch_number' : 'number', __('purchasing.errors.batch_in_warehouse', ['batch' => $batchNo]));
        }

        $order = PurchaseOrder::create([
            'tenant_id' => $tenantId,
            'po_number' => $row['number'],
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouseId,
            'created_by' => $this->user->id,
            'status' => 'received',
            'stock_added' => true,
            'order_date' => $delivered->toDateString(),
            'expected_date' => $delivered->toDateString(),
            'received_date' => $delivered->toDateString(),
            'subtotal' => $total,
            'tax_amount' => 0,
            'total' => $total,
            'notes' => isset($row['notes']) ? "{$note}. {$row['notes']}" : $note,
        ]);

        $order->lines()->create([
            'product_id' => $product->id,
            'batch_no' => $batchNo,
            'unit_qty' => $quantity,
            'cost_per_unit' => $unitCost,
            'qty_cartons' => $quantity,
            'cost_per_carton' => $cartonCost,
            'total' => $total,
        ]);

        $batch = StockMovementContext::run(
            ['type' => 'purchase_receipt', 'reference_type' => 'purchase_order', 'reference_id' => $order->id, 'user_id' => $this->user->id, 'notes' => $note],
            fn () => app(GoodsReceiptService::class)->receive([
                'tenant_id' => $tenantId,
                'product_id' => $product->id,
                'warehouse_id' => $warehouseId,
                'batch_no' => $batchNo,
                'qty_cartons' => $quantity,
                'cost_per_carton' => $cartonCost,
                'exp_date' => $expires->toDateString(),
                'rcv_date' => $delivered->toDateString(),
                'source_po_id' => $order->id,
            ]),
        );

        StockMovement::query()->where('batch_id', $batch->id)->update(['occurred_at' => $delivered->startOfDay()]);

        $value = round($quantity * $cartonCost, 2);

        if ($value > 0) {
            app(JournalPostingService::class)->post(
                $tenantId,
                $order->id,
                new JournalLabel('accounting.journal.imported_purchase_order', ['order' => $row['number']], 'purchase_order'),
                [['account_code' => '1300', 'debit' => $value], ['account_code' => '3300', 'credit' => $value]],
                $this->user->id,
                $delivered,
            );
        }

        if ($product->supplier_id === null) {
            $product->update(['supplier_id' => $supplier->id]);
        }

        return 'created';
    }

    public function module(): string
    {
        return 'purchasing';
    }

    public function entity(): string
    {
        return 'PurchaseOrder';
    }
}
