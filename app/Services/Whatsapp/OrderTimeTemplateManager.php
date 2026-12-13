<?php

namespace App\Services\Whatsapp;

use App\Models\WaAccount;
use App\Models\WaTemplate;
use Illuminate\Support\Facades\Log;

/**
 * Il messaggio "orario dell'ordine spostato" su ogni numero collegato.
 *
 * Si crea da solo: al collegamento del numero e, per i numeri già collegati,
 * con wa:sync-templates --all (ogni notte). Non c'è nulla da comunicare al
 * gestionale: manda il template per nome e, finché Meta non l'ha approvato,
 * l'invio non riesce e al cliente arriva solo la mail.
 */
class OrderTimeTemplateManager
{
    public function __construct(private MetaGraph $meta)
    {
    }

    /** Crea le lingue che mancano, poi legge gli stati da Meta. */
    public function ensure(WaAccount $account): void
    {
        foreach (array_keys(OrderTimeTemplate::DEFAULTS) as $language) {
            if ($account->orderTimeTemplates()->where('language', $language)->exists()) {
                continue;
            }

            try {
                $created = $this->meta->createTemplate($account->waba_id, OrderTimeTemplate::definition($language), $account->token);
            } catch (\Throwable $e) {
                Log::warning('(WA Templates) Messaggio cambio orario non creato', [
                    'account' => $account->id,
                    'language' => $language,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if ($created === null) {
                continue; // c'era già su Meta: lo legge sync() qui sotto
            }

            $this->store($account, $language, $created);
        }

        $this->sync($account);
    }

    /** Allinea stati (e righe mancanti) con quello che c'è su Meta. */
    public function sync(WaAccount $account): void
    {
        foreach ($this->meta->templates($account->waba_id, $account->token, OrderTimeTemplate::BASE_NAME) as $item) {
            $language = (string) ($item['language'] ?? '');

            if ($item['name'] !== OrderTimeTemplate::BASE_NAME || ! isset(OrderTimeTemplate::DEFAULTS[$language])) {
                continue;
            }

            $this->store($account, $language, $item);
        }
    }

    private function store(WaAccount $account, string $language, array $item): WaTemplate
    {
        $text = OrderTimeTemplate::DEFAULTS[$language];
        $template = WaTemplate::firstOrNew([
            'wa_account_id' => $account->id,
            'kind' => WaTemplate::KIND_ORDER_TIME,
            'name' => OrderTimeTemplate::BASE_NAME,
            'language' => $language,
        ]);

        $template->fill(array_filter([
            'meta_id' => $template->meta_id ?: (isset($item['id']) ? (string) $item['id'] : null),
            'status' => strtoupper((string) ($item['status'] ?? $template->status ?? WaTemplate::PENDING)),
            'category' => isset($item['category']) ? strtoupper((string) $item['category']) : null,
        ]));
        $template->body = ReminderTemplate::normalize($text['body']);
        $template->params = OrderTimeTemplate::PARAMS;
        $template->buttons = $text['buttons'];
        $template->reason = $template->status === WaTemplate::REJECTED ? ('Rifiutato da Meta (' . ($item['rejected_reason'] ?? 'motivo non indicato') . ').') : null;
        $template->save();

        return $template;
    }
}
