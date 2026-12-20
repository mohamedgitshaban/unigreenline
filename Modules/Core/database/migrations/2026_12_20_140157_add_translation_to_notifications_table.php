<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            // What the notification says, as a language key (`sales.notifications.credit_warning`) and the values
            // that fill its placeholders. The reader's language is only known when the notification is read, so the
            // words are put together then; `title` and `body` keep the English text for rows made before this
            // column existed, and for searching.
            $table->string('translation_key')->nullable()->after('body');
            $table->json('translation_params')->nullable()->after('translation_key');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn(['translation_key', 'translation_params']);
        });
    }
};
