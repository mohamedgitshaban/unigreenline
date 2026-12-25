<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Services\DocumentNumberService;

return new class extends Migration
{
    /**
     * A write-off used to be identified by its ULID only; it now also has a readable number (WO-000123), unique per company.
     */
    public function up(): void
    {
        Schema::table('recaps', function (Blueprint $table) {
            $table->string('number', 40)->nullable()->after('id');
            $table->unique(['tenant_id', 'number'], 'recaps_tenant_number_unique');
        });

        $numbers = app(DocumentNumberService::class);

        // The rows that exist are numbered oldest first (ULIDs sort by creation time) and each company's counter starts after them.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $counter = 0;

            DB::table('recaps')->where('tenant_id', $tenantId)->orderBy('id')->select('id')
                ->chunkById(500, function ($rows) use (&$counter) {
                    foreach ($rows as $row) {
                        $counter++;

                        DB::table('recaps')->where('id', $row->id)->update(['number' => 'WO-'.str_pad((string) $counter, 6, '0', STR_PAD_LEFT)]);
                    }
                });

            if ($counter > 0) {
                $numbers->startAt($tenantId, 'recap', $counter + 1);
            }
        }
    }

    public function down(): void
    {
        Schema::table('recaps', function (Blueprint $table) {
            $table->dropUnique('recaps_tenant_number_unique');
            $table->dropColumn('number');
        });
    }
};
