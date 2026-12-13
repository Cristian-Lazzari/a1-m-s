<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un modello di messaggio approvato da Meta su un numero di un ristorante:
 * una versione del promemoria (kind = reminder) o un messaggio promozionale
 * delle campagne (kind = marketing) o l'avviso di orario dell'ordine
 * spostato (kind = order_time).
 */
class WaTemplate extends Model
{
    public const PENDING = 'PENDING';
    public const APPROVED = 'APPROVED';
    public const REJECTED = 'REJECTED';
    /** Sostituita da una versione più nuova prima di essere approvata. */
    public const SUPERSEDED = 'SUPERSEDED';

    public const KIND_REMINDER = 'reminder';
    public const KIND_MARKETING = 'marketing';
    /** Avviso al cliente: il locale ha spostato l'orario del suo ordine. */
    public const KIND_ORDER_TIME = 'order_time';

    protected $fillable = [
        'wa_account_id',
        'kind',
        'name',
        'language',
        'meta_id',
        'status',
        'category',
        'body',
        'header',
        'params',
        'buttons',
        'reason',
        'current',
    ];

    protected $casts = [
        'params' => 'array',
        'header' => 'array',
        'buttons' => 'array',
        'current' => 'boolean',
    ];

    public function account()
    {
        return $this->belongsTo(WaAccount::class, 'wa_account_id');
    }

    /** Quello che il gestionale deve sapere: niente id di Meta, niente token. */
    public function toTenantArray(): array
    {
        return [
            'name' => $this->name,
            'kind' => $this->kind ?? self::KIND_REMINDER,
            'header' => $this->header,
            'language' => $this->language,
            'status' => $this->status,
            'category' => $this->category,
            'body' => $this->body,
            'params' => $this->params,
            'buttons' => $this->buttons,
            'reason' => $this->reason,
            'current' => $this->current,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
