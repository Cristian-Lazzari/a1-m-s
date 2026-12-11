<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accanto al promemoria (kind = reminder) i messaggi promozionali delle
 * campagne (kind = marketing): stessi stati di Meta, ma nessuna "versione in
 * uso" per lingua, e un'eventuale foto in testa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_templates', function (Blueprint $table) {
            $table->string('kind', 20)->default('reminder')->after('wa_account_id');
            // {"type": "IMAGE"} se il messaggio ha una foto in testa.
            $table->json('header')->nullable()->after('body');
            $table->index(['wa_account_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('wa_templates', function (Blueprint $table) {
            $table->dropIndex(['wa_account_id', 'kind']);
            $table->dropColumn(['kind', 'header']);
        });
    }
};
