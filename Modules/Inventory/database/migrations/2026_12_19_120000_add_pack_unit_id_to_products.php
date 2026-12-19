<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * A product's pack unit is now one of the company's units (`pack_unit_id`); the `pack_unit` name stays beside it as
     * a copy, so exports, searches and printouts keep reading it from the product's own row. Every name already on a
     * product is matched to the company's unit of that name, which is created when there is none yet.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignUlid('pack_unit_id')->nullable()->after('sku')->constrained('units')->restrictOnDelete();
        });

        DB::table('products')->select('tenant_id', 'pack_unit')->distinct()->get()->each(function (object $row) {
            $unitId = DB::table('units')->where('tenant_id', $row->tenant_id)->where('name', $row->pack_unit)->value('id');

            if ($unitId === null) {
                $unitId = Str::lower((string) Str::ulid());

                DB::table('units')->insert([
                    'id' => $unitId,
                    'tenant_id' => $row->tenant_id,
                    'name' => $row->pack_unit,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('products')->where('tenant_id', $row->tenant_id)->where('pack_unit', $row->pack_unit)->update(['pack_unit_id' => $unitId]);
        });
    }

    /**
     * The units created for old names are left in the company's list.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pack_unit_id');
        });
    }
};
