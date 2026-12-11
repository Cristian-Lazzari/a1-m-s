<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Numeri in "coexistence": il ristoratore continua a usare il suo numero
 * nell'app WhatsApp Business e l'hub ci manda i promemoria via Cloud API.
 *
 * Meta scollega questi numeri da sola (es. app non aperta per ~14 giorni):
 * per questo si tiene quando e perché, oltre allo stato "disconnected".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_accounts', function (Blueprint $table) {
            $table->boolean('coexistence')->default(false)->after('status');
            // request_id delle due sincronizzazioni (contatti e cronologia) da
            // fare una volta sola entro 24 ore: servono al supporto Meta.
            $table->string('contacts_sync_request_id', 128)->nullable()->after('coexistence');
            $table->string('history_sync_request_id', 128)->nullable()->after('contacts_sync_request_id');
            $table->text('sync_error')->nullable()->after('history_sync_request_id');
            $table->timestamp('disconnected_at')->nullable()->after('sync_error');
            $table->string('disconnect_reason', 64)->nullable()->after('disconnected_at');
        });
    }

    public function down(): void
    {
        Schema::table('wa_accounts', function (Blueprint $table) {
            $table->dropColumn([
                'coexistence',
                'contacts_sync_request_id',
                'history_sync_request_id',
                'sync_error',
                'disconnected_at',
                'disconnect_reason',
            ]);
        });
    }
};
