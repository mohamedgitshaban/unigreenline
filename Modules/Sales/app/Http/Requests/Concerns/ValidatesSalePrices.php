<?php

namespace Modules\Sales\Http\Requests\Concerns;

use Illuminate\Validation\Validator;
use Modules\Inventory\Exceptions\UnitConversionException;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Services\UnitConverter;
use Modules\Sales\Services\AdminSalesOverrideService;
use Modules\Sales\Support\SalePrice;

/**
 * A price sent with an order line is the product's price for the unit the line is sold in, or nothing: the server
 * works the price out itself when none is sent. Only an administrator may set a different one (the order records
 * that it was). A form that left a carton's price against a pack, or a request with a made-up price, is refused with
 * the price the line should have.
 */
trait ValidatesSalePrices
{
    private function validateSalePrices(Validator $validator): void
    {
        if (AdminSalesOverrideService::appliesTo($this->user())) {
            return;
        }

        $lines = (array) $this->input('lines', []);
        $products = Product::query()->with('units')->where('tenant_id', $this->user()->tenant_id)
            ->whereIn('id', array_filter(array_column($lines, 'product_id')))->get()->keyBy('id');

        foreach ($lines as $index => $line) {
            $product = $products[$line['product_id'] ?? ''] ?? null;

            if ($product === null || filter_var($line['is_gift'] ?? false, FILTER_VALIDATE_BOOLEAN) || ! is_numeric($line['unit_price'] ?? null)) {
                continue;
            }

            try {
                $baseQty = app(UnitConverter::class)->baseQty($product, $line['unit_id'] ?? null) ?? (($line['unit'] ?? null) === 'Carton' ? $product->carton_qty : 1);
            } catch (UnitConversionException) {
                // Not one of the product's units: the order says so itself when it is priced.
                continue;
            }

            $price = SalePrice::forBase($product, $baseQty);

            if (abs((float) $line['unit_price'] - $price) >= 0.005) {
                $validator->errors()->add("lines.{$index}.unit_price", __('sales.validation.price_not_the_list_price', ['price' => number_format($price, 2, '.', '')]));
            }
        }
    }
}
