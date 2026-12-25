<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * A product's packaging now lives only in its units (`product_units`, smallest first): its pack unit is the first
     * unit and its carton size the base quantity of the last. The product's own `pack_unit`, `pack_unit_id` and
     * `carton_qty` were a second copy of that and are dropped.
     *
     * A product that has units keeps them. One that has none gets them from the copy it is about to lose: its pack
     * unit, then a "Carton" unit holding `carton_qty` of it when that is above 1, so a product with a carton size of 1
     * is packed in its pack unit alone. Stock is counted in the same packs as before, so no quantity changes.
     */
    public function up(): void
    {
        DB::table('products')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('product_units')->whereColumn('product_units.product_id', 'products.id'))
            ->orderBy('id')
            ->chunkById(200, function ($products) {
                foreach ($products as $product) {
                    $packUnitId = $product->pack_unit_id ?? $this->unitId($product->tenant_id, $product->pack_unit);
                    $cartonQty = max(1, (int) $product->carton_qty);

                    $this->addLevel($product->id, $packUnitId, 0, null, 1);

                    if ($cartonQty > 1) {
                        $cartonName = $this->unitName($packUnitId) === 'Carton' ? "Carton of {$cartonQty}" : 'Carton';

                        $this->addLevel($product->id, $this->unitId($product->tenant_id, $cartonName), 1, $cartonQty, $cartonQty);
                    }
                }
            });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pack_unit_id');
            $table->dropColumn(['pack_unit', 'carton_qty']);
        });
    }

    /**
     * The columns come back filled from each product's units. The units themselves stay.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('pack_unit')->default('')->after('sku');
            $table->unsignedInteger('carton_qty')->default(1)->after('pack_unit');
            $table->foreignUlid('pack_unit_id')->nullable()->after('sku')->constrained('units')->restrictOnDelete();
        });

        DB::table('products')->orderBy('id')->chunkById(200, function ($products) {
            foreach ($products as $product) {
                $levels = DB::table('product_units')->where('product_id', $product->id)->orderBy('position')->get();
                $smallest = $levels->first();

                if ($smallest === null) {
                    continue;
                }

                DB::table('products')->where('id', $product->id)->update([
                    'pack_unit_id' => $smallest->unit_id,
                    'pack_unit' => $this->unitName($smallest->unit_id),
                    'carton_qty' => max(1, (int) $levels->max('base_qty')),
                ]);
            }
        });
    }

    private function addLevel(string $productId, string $unitId, int $position, ?int $contains, int $baseQty): void
    {
        DB::table('product_units')->insert([
            'id' => Str::lower((string) Str::ulid()),
            'product_id' => $productId,
            'unit_id' => $unitId,
            'position' => $position,
            'contains' => $contains,
            'base_qty' => $baseQty,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The company's unit of that name, added when it has none.
     */
    private function unitId(string $tenantId, string $name): string
    {
        $id = DB::table('units')->where('tenant_id', $tenantId)->where('name', $name)->value('id');

        if ($id !== null) {
            return $id;
        }

        $id = Str::lower((string) Str::ulid());

        DB::table('units')->insert(['id' => $id, 'tenant_id' => $tenantId, 'name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function unitName(string $unitId): string
    {
        return (string) DB::table('units')->where('id', $unitId)->value('name');
    }
};
