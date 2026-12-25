<?php

namespace Modules\Inventory\Imports;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Exceptions\ImportRowException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Services\ProductUnitService;
use Modules\Purchasing\Models\Supplier;

/**
 * Products are matched by SKU within the tenant. Category (by name or code)
 * and supplier (by name) must already exist. A product's packaging is read from two columns: "Pack Unit" is its
 * smallest unit (found by name in the company's units, or added) and "Carton Qty" how many of them make a carton;
 * above one, the product gets a "Carton" unit holding that many, otherwise it is packed in the pack unit alone.
 *
 * Also reads the company's "Product Master Sheet" (Product Code, Product Name English, Category, Packaging,
 * Standard Cost, Tax Category, Active Status ...). That sheet is the source of its categories, so a category
 * that doesn't exist yet is created, and a cell it still has to fill in ("NEEDED") falls back to a neutral
 * default: the product's nature ("Oil", "Service" ...) as its category (else "Uncategorized"), pack unit "Pack",
 * one pack per carton, zero prices. Its supplier is the factory its production orders name on the workbook's
 * production sheet.
 */
class ProductImport extends ImportDefinition
{
    public function sheetNames(): array
    {
        return ['Product Master Sheet', 'Products'];
    }

    public function aliases(): array
    {
        return [
            'product_code' => 'sku',
            'product_name_english' => 'name',
            'product_name_arabic' => 'name_arabic',
            'packaging' => 'pack_unit',
            'standard_cost' => 'pack_cost_price',
            'cost_price' => 'pack_cost_price',
            'sales_price' => 'pack_selling_price',
            'minimum_stock' => 'min_stock_cartons',
            'active_status' => 'active',
        ];
    }

    public function prepare(array $rows, array $headings): array
    {
        $this->workbookFormat = in_array('product_code', $headings, true);
        $suppliers = $this->workbookFormat ? $this->factoryByProduct() : [];

        foreach ($rows as $sheetRow => $row) {
            $active = isset($row['active']) ? strtolower($row['active']) : null;
            $row['active'] = match ($active) {
                'active' => '1',
                'inactive' => '0',
                default => $active,
            };

            if ($this->workbookFormat) {
                $row['name'] ??= $row['name_arabic'] ?? null;
                // The sheet's own grouping stands in when its category is still to be filled in.
                $row['category'] ??= $row['product_nature'] ?? 'Uncategorized';
                $row['supplier'] ??= $suppliers[$row['sku'] ?? ''] ?? null;
                $row['pack_unit'] ??= $row['default_sales_unit'] ?? 'Pack';
                $row['carton_qty'] ??= '1';
                $row['pack_cost_price'] ??= '0';
                $row['pack_selling_price'] ??= $row['retail_price'] ?? '0';
                $row['tax_pct'] ??= isset($row['tax_category']) && str_contains(strtolower($row['tax_category']), 'non') ? '0' : null;
            }

            $rows[$sheetRow] = $row;
        }

        return $rows;
    }

    /**
     * Product code => the supplier or factory its production orders name on the workbook's production sheet,
     * for the suppliers that exist (the sheet has no supplier column of its own for products).
     *
     * @return array<string, string>
     */
    private function factoryByProduct(): array
    {
        $known = Supplier::query()->where('tenant_id', $this->user->tenant_id)->pluck('name')->all();
        $factories = [];

        foreach ($this->otherSheet(['Production 24, 25, 26', 'Production']) as $row) {
            $code = trim((string) ($row['product_code'] ?? ''));
            $factory = trim((string) ($row['supplier_or_manufacturer'] ?? ''));

            if ($code !== '' && in_array($factory, $known, true)) {
                $factories[$code] ??= $factory;
            }
        }

        return $factories;
    }

    public function columns(): array
    {
        return [
            'SKU', 'Name', 'Category', 'Supplier', 'Pack Unit', 'Carton Qty', 'Pack Cost Price',
            'Pack Selling Price', 'Min Selling Price', 'Discount Pct', 'Tax Pct', 'Min Stock Cartons', 'Reorder Level', 'Active',
        ];
    }

    public function requiredColumns(): array
    {
        return ['SKU', 'Name', 'Category', 'Pack Unit', 'Carton Qty', 'Pack Cost Price', 'Pack Selling Price'];
    }

    public function exampleRow(): array
    {
        return ['AMX-100', 'Amoxicillin 100ml', 'Antibiotics', 'Acme Pharma', 'Bottle', 24, 40, 55, 50, 0, 14, 10, 20, 'yes'];
    }

    public function rules(): array
    {
        return [
            'sku' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string'],
            'supplier' => ['nullable', 'string'],
            'pack_unit' => ['required', 'string', 'max:255'],
            'carton_qty' => ['required', 'integer', 'min:1'],
            'pack_cost_price' => ['required', 'numeric', 'min:0'],
            'pack_selling_price' => ['required', 'numeric', 'min:0'],
            'min_selling_price' => ['nullable', 'numeric', 'min:0', 'lte:pack_selling_price'],
            'discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tax_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'min_stock_cartons' => ['nullable', 'integer', 'min:0'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
            'active' => ['nullable', Rule::in(['1', '0', 'true', 'false', 'yes', 'no'])],
        ];
    }

    public function persist(array $row, bool $updateExisting): string
    {
        $tenantId = $this->user->tenant_id;

        $category = ProductCategory::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('name', $row['category'])->orWhere('code', $row['category']))
            ->first();

        if ($category === null && $this->workbookFormat) {
            $category = ProductCategory::create(['tenant_id' => $tenantId, 'name' => $row['category']]);
        }

        if ($category === null) {
            throw new ImportRowException('category', __('inventory.import.no_category', ['name' => $row['category']]));
        }

        $supplierId = null;

        if (isset($row['supplier'])) {
            $supplierId = Supplier::query()->where('tenant_id', $tenantId)->where('name', $row['supplier'])->value('id')
                ?? throw new ImportRowException('supplier', __('inventory.import.no_supplier', ['name' => $row['supplier']]));
        }

        $match = ['tenant_id' => $tenantId, 'sku' => $row['sku']];

        $status = $this->upsertRecord(
            Product::class,
            $match,
            [
                'category_id' => $category->id,
                'supplier_id' => $supplierId,
                'name' => $row['name'],
                'pack_cost_price' => $row['pack_cost_price'],
                'pack_selling_price' => $row['pack_selling_price'],
                'min_selling_price' => $row['min_selling_price'] ?? null,
                'discount_pct' => $row['discount_pct'] ?? null,
                'tax_pct' => $row['tax_pct'] ?? null,
                'min_stock_cartons' => $row['min_stock_cartons'] ?? null,
                'reorder_level' => $row['reorder_level'] ?? null,
                'active' => $this->toBool($row['active'] ?? null),
            ],
            $updateExisting,
        );

        if ($status === 'created' || $updateExisting) {
            $status = $this->packageProduct(Product::query()->where($match)->firstOrFail(), $row, $status);
        }

        return $status;
    }

    /**
     * Gives the product the packaging its row asks for. An existing product keeps its ladder unless the row changes
     * it, and then the stock on hand is counted again in the new carton, as when its units are edited.
     */
    private function packageProduct(Product $product, array $row, string $status): string
    {
        $levels = [['unit_id' => $this->unitNamed($product->tenant_id, $row['pack_unit'])]];

        if ((int) $row['carton_qty'] > 1) {
            $levels[] = ['unit_id' => $this->unitNamed($product->tenant_id, $this->cartonUnitName($row['pack_unit'], (int) $row['carton_qty'])), 'contains' => (int) $row['carton_qty']];
        }

        $current = $product->units->map(fn ($level) => [$level->unit_id, $level->contains])->all();

        if ($current === array_map(fn (array $level) => [$level['unit_id'], $level['contains'] ?? null], $levels)) {
            return $status;
        }

        try {
            app(ProductUnitService::class)->sync($product, $levels);
        } catch (ValidationException $e) {
            throw new ImportRowException('carton_qty', (string) collect($e->errors())->flatten()->first());
        }

        return $status === 'created' ? $status : 'updated';
    }

    /**
     * A pack unit that is itself called "Carton" cannot hold the carton of it as well, so that carton is named for its size.
     */
    private function cartonUnitName(string $packUnit, int $cartonQty): string
    {
        return strcasecmp($packUnit, 'Carton') === 0 ? "Carton of {$cartonQty}" : 'Carton';
    }

    private function unitNamed(string $tenantId, string $name): string
    {
        return Unit::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => $name])->id;
    }

    public function module(): string
    {
        return 'inventory';
    }

    public function entity(): string
    {
        return 'Product';
    }
}
