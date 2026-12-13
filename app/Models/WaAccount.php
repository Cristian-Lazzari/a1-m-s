<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Numero WhatsApp di un ristorante, collegato con l'Embedded Signup.
 *
 * coexistence = il numero resta anche nell'app WhatsApp Business del ristoratore.
 */
class WaAccount extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ERROR = 'error';
    /** Meta ha tolto il numero all'hub (app non aperta da 14 giorni, scollegato dal ristoratore…). */
    public const STATUS_DISCONNECTED = 'disconnected';

    protected $fillable = [
        'tenant_id',
        'waba_id',
        'phone_number_id',
        'business_id',
        'display_phone',
        'verified_name',
        'token',
        'pin',
        'status',
        'last_error',
        'coexistence',
        'contacts_sync_request_id',
        'history_sync_request_id',
        'sync_error',
        'disconnected_at',
        'disconnect_reason',
    ];

    protected $casts = [
        'coexistence' => 'boolean',
        'disconnected_at' => 'datetime',
        'token' => 'encrypted',
        'pin' => 'encrypted',
    ];

    protected $hidden = ['token', 'pin'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Le versioni del promemoria (i messaggi promozionali stanno a parte). */
    public function templates()
    {
        return $this->hasMany(WaTemplate::class)->where('kind', WaTemplate::KIND_REMINDER);
    }

    /** I messaggi promozionali delle campagne del ristorante. */
    public function marketingTemplates()
    {
        return $this->hasMany(WaTemplate::class)->where('kind', WaTemplate::KIND_MARKETING);
    }

    /** L'avviso al cliente quando il locale sposta l'orario di un ordine. */
    public function orderTimeTemplates()
    {
        return $this->hasMany(WaTemplate::class)->where('kind', WaTemplate::KIND_ORDER_TIME);
    }
}
