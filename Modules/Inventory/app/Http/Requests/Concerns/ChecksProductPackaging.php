<?php

namespace Modules\Inventory\Http\Requests\Concerns;

use Illuminate\Validation\Validator;
use Modules\Inventory\Models\Product;

/**
 * Cross-field checks shared by product create and update: the packaging
 * ladder's shape (largest unit first, so only the first unit may leave `contains` empty), the minimum selling price never exceeding the selling price, and a selling price under the cost
 * only being saved when the request says (`confirm_below_cost`) that it is meant.
 */
trait ChecksProductPackaging
{
    protected function packagingChecks(?Product $existing = null): \Closure
    {
        return function (Validator $validator) use ($existing) {
            foreach (array_values((array) $this->input('units', [])) as $index => $level) {
                $contains = $level['contains'] ?? null;

                if ($index === 0 && $contains !== null) {
                    $validator->errors()->add('units.0.contains', __('inventory.validation.largest_unit_contains_nothing'));
                }

                if ($index > 0 && $contains === null) {
                    $validator->errors()->add("units.{$index}.contains", __('inventory.validation.unit_contains_required'));
                }
            }

            $min = $this->input('min_selling_price');
            $selling = $this->input('pack_selling_price', $existing?->pack_selling_price);

            if ($min !== null && $selling !== null && (float) $min > (float) $selling) {
                $validator->errors()->add('min_selling_price', __('inventory.validation.min_price_above_price'));
            }

            if ($this->sellsBelowCostWithoutSayingSo($existing)) {
                $validator->errors()->add('confirm_below_cost', __('inventory.validation.selling_below_cost'));
            }
        };
    }

    /**
     * Whether this request puts the selling price under the cost and has not been confirmed. A product already under
     * its cost is not asked about again unless the request changes one of the two prices; the cost is not named in the
     * message because not everyone who edits a product may see it.
     */
    private function sellsBelowCostWithoutSayingSo(?Product $existing): bool
    {
        if ($this->boolean('confirm_below_cost')) {
            return false;
        }

        $cost = $this->input('pack_cost_price', $existing?->pack_cost_price);
        $selling = $this->input('pack_selling_price', $existing?->pack_selling_price);

        if ($cost === null || $selling === null || $this->toCents($selling) >= $this->toCents($cost)) {
            return false;
        }

        return $existing === null
            || $this->toCents($cost) !== $this->toCents($existing->pack_cost_price)
            || $this->toCents($selling) !== $this->toCents($existing->pack_selling_price);
    }

    private function toCents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
