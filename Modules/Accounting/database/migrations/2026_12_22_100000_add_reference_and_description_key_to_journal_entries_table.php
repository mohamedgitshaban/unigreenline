<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            // What kind of document `ref` points at (invoice, collection, payroll_run...); null for manual entries and entries not yet traced.
            $table->string('ref_type', 40)->nullable()->after('ref')->index();
            // The words of `description` as a language key and its values, so they can be read in the reader's language.
            $table->string('description_key')->nullable()->after('description');
            $table->json('description_params')->nullable()->after('description_key');
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropIndex(['ref_type']);
            $table->dropColumn(['ref_type', 'description_key', 'description_params']);
        });
    }
};
