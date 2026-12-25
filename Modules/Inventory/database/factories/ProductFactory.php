<?php

namespace Modules\Inventory\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\Unit;
use WeakMap;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /** The packaging asked for by each product being built, until the product is saved and its units can be written. */
    private static ?WeakMap $packaging = null;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'category_id' => ProductCategory::factory(),
            'supplier_id' => null,
            'name' => fake()->unique()->words(3, true),
            'sku' => fake()->unique()->bothify('PRD-#####'),
            'pack_unit' => 'Vial 100ml',
            'carton_qty' => fake()->numberBetween(10, 100),
            'pack_cost_price' => fake()->randomFloat(2, 5, 50),
            'pack_selling_price' => fake()->randomFloat(2, 10, 80),
            'discount_pct' => 0,
            'tax_pct' => 14,
            'min_stock_cartons' => 10,
            'reorder_level' => 20,
            'active' => true,
        ];
    }

    /**
     * The product's packaging is not stored on the product but as its units, so `pack_unit` (a unit name),
     * `pack_unit_id` and `carton_qty` — which tests and states still say — are taken out here and turned into the
     * ladder once the product is saved: the pack unit, then a "Master Carton" (a name no test or seeder uses, so units they add themselves never clash with it) holding `carton_qty` of it when that is above 1.
     */
    public function newModel(array $attributes = []): Model
    {
        $packaging = Arr::only($attributes, ['pack_unit', 'pack_unit_id', 'carton_qty']);
        $product = parent::newModel(Arr::except($attributes, array_keys($packaging)));

        self::$packaging ??= new WeakMap;
        self::$packaging[$product] = $packaging;

        return $product;
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Product $product) {
            $packaging = self::$packaging[$product] ?? [];
            $packUnitId = $packaging['pack_unit_id'] ?? Unit::query()->firstOrCreate(['tenant_id' => $product->tenant_id, 'name' => $packaging['pack_unit'] ?? 'Vial 100ml'])->id;
            $cartonQty = (int) ($packaging['carton_qty'] ?? 1);

            $product->units()->create(['unit_id' => $packUnitId, 'position' => 0, 'contains' => null, 'base_qty' => 1]);

            if ($cartonQty > 1) {
                $product->units()->create([
                    'unit_id' => Unit::query()->firstOrCreate(['tenant_id' => $product->tenant_id, 'name' => 'Master Carton'])->id,
                    'position' => 1, 'contains' => $cartonQty, 'base_qty' => $cartonQty,
                ]);
            }

            $product->unsetRelation('units');
        });
    }

    /**
     * A product whose carton is listed at `$cartonPrice`, in cartons of `$cartonQty` packs: the price a non-admin sale
     * has to be sent at is then known exactly, whatever the random pack price would have been.
     */
    public function listedAt(float $cartonPrice, int $cartonQty = 10): static
    {
        return $this->state(['carton_qty' => $cartonQty, 'pack_selling_price' => round($cartonPrice / $cartonQty, 2)]);
    }
}
