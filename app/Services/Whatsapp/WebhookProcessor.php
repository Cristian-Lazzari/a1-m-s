<?php

namespace App\Services\Whatsapp;

use App\Models\Tenant;
use App\Models\WaAccount;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\Tenants\DeliveryService;
use App\Services\WaFailureAlertService;
use Illuminate\Support\Facades\Log;

/**
 * Smista un webhook di Meta.
 *
 *  - numero di un ristorante  → tutto il blocco va al suo gestionale (/inbound)
 *  - numero di piattaforma    → la risposta del ristoratore va al gestionale
 *                               che aveva mandato il messaggio citato (/platform-reply)
 *
 * In entrambi i casi l'hub aggiorna la finestra di 24 ore e lo stato dei
 * messaggi che ha mandato. Nessuna logica su prenotazioni o ordini: quella è
 * del ristorante.
 */
class WebhookProcessor
{
    /**
     * Webhook dei numeri in coexistence (app WhatsApp Business): messaggi
     * scritti dal ristoratore dall'app, cronologia e contatti sincronizzati.
     * L'hub non li usa: si accettano e basta.
     */
    private const BUSINESS_APP_FIELDS = ['smb_message_echoes', 'history', 'smb_app_state_sync'];

    /** Il cliente ha rifiutato di condividere la cronologia: non blocca nulla. */
    private const HISTORY_DECLINED = 2593109;

    /** Perché Meta ha tolto il numero all'hub, detto al ristoratore. */
    private const DISCONNECT_REASONS = [
        'PRIMARY_INACTIVITY' => "l'app WhatsApp Business non è stata aperta sul telefono per circa 14 giorni",
        'COMPANION_INACTIVITY' => 'un dispositivo collegato è rimasto inattivo per circa 30 giorni',
        'ACCOUNT_DISCONNECTED' => "l'account WhatsApp è stato scollegato o bloccato da Meta",
        'BUSINESS_DOWNGRADE' => "il numero è passato all'app WhatsApp normale (non Business)",
        'CHANGE_NUMBER' => 'il numero è stato cambiato nell\'app WhatsApp Business',
        'USER_RE_REGISTERED' => 'il numero è stato registrato di nuovo su un altro telefono',
        'PARTNER_REMOVED' => 'il collegamento con il gestionale è stato rimosso',
        'ACCOUNT_OFFBOARDED' => 'il numero è stato spostato o registrato di nuovo su un altro telefono',
    ];

    public function __construct(
        private ServiceWindow $window,
        private DeliveryService $deliveries,
        private TemplateManager $templates,
    ) {
    }

    /** @return int[] id delle consegne create, da tentare dopo aver risposto a Meta */
    public function process(array $payload): array
    {
        $deliveryIds = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = $change['field'] ?? 'messages';

                if (in_array($field, ['message_template_status_update', 'template_category_update'], true)) {
                    if ($id = $this->templateUpdate((string) ($entry['id'] ?? ''), $field, (array) ($change['value'] ?? []))) {
                        $deliveryIds[] = $id;
                    }

                    continue;
                }

                if ($field === 'account_update') {
                    array_push($deliveryIds, ...$this->accountUpdate((string) ($entry['id'] ?? ''), (array) ($change['value'] ?? [])));

                    continue;
                }

                if (in_array($field, self::BUSINESS_APP_FIELDS, true)) {
                    $this->businessAppEvent($field, (array) ($change['value'] ?? []));

                    continue;
                }

                if ($field !== 'messages') {
                    continue;
                }

                $value = (array) ($change['value'] ?? []);
                $phoneNumberId = (string) data_get($value, 'metadata.phone_number_id', '');

                if ($phoneNumberId === '') {
                    continue;
                }

                if ($phoneNumberId !== (string) config('whatsapp.platform.phone_number_id')) {
                    $value = $this->withoutPlatformMessages($value);

                    if ($value === null) {
                        continue;
                    }
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    if (! empty($message['from'])) {
                        $this->window->touch($phoneNumberId, (string) $message['from']);
                    }
                }

                $this->trackStatuses($phoneNumberId, (array) ($value['statuses'] ?? []));

                if ($phoneNumberId === (string) config('whatsapp.platform.phone_number_id')) {
                    array_push($deliveryIds, ...$this->platform($value));

                    continue;
                }

                $account = WaAccount::with('tenant')->where('phone_number_id', $phoneNumberId)->first();

                if (! $account || ! $account->tenant) {
                    Log::warning('(WA Webhook) Evento per un numero che non conosciamo', ['phone_number_id' => $phoneNumberId]);

                    continue;
                }

                $deliveryIds[] = $this->deliveries->queue($account->tenant, 'inbound', ['value' => $value])->id;
            }
        }

        return $deliveryIds;
    }

    /**
     * Stato del numero di un ristorante. Ci interessano solo gli eventi che lo
     * tolgono all'hub (i promemoria devono fermarsi e il ristoratore deve
     * saperlo) e il ricollegamento dopo un cambio di telefono.
     *
     * @return int[]
     */
    private function accountUpdate(string $entryId, array $value): array
    {
        $event = (string) ($value['event'] ?? '');

        if (! in_array($event, ['PARTNER_REMOVED', 'ACCOUNT_OFFBOARDED', 'ACCOUNT_RECONNECTED'], true)) {
            return [];
        }

        // Per PARTNER_* il WABA è in waba_info; negli altri eventi è entry.id.
        $wabaId = (string) (data_get($value, 'waba_info.waba_id') ?: $entryId);
        $accounts = $wabaId !== '' ? WaAccount::with('tenant')->where('waba_id', $wabaId)->get() : collect();

        if ($accounts->isEmpty()) {
            Log::warning('(WA Webhook) account_update per un WABA che non conosciamo', ['waba_id' => $wabaId, 'event' => $event]);

            return [];
        }

        $ids = [];

        foreach ($accounts as $account) {
            $id = $event === 'ACCOUNT_RECONNECTED'
                ? $this->reconnected($account)
                : $this->disconnected($account, (string) (data_get($value, 'disconnection_info.reason') ?: $event), $value);

            if ($id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function disconnected(WaAccount $account, string $reason, array $value): ?int
    {
        if ($account->status === WaAccount::STATUS_DISCONNECTED || ! $account->tenant) {
            return null;
        }

        $why = self::DISCONNECT_REASONS[$reason] ?? 'Meta ha scollegato il numero (' . $reason . ')';
        $message = "Numero WhatsApp scollegato: {$why}. Ricollegalo dal gestionale per riattivare i promemoria.";

        $account->update([
            'status' => WaAccount::STATUS_DISCONNECTED,
            'disconnected_at' => now(),
            'disconnect_reason' => mb_substr($reason, 0, 64),
            'last_error' => $message,
        ]);

        Log::warning('(WA Webhook) Numero scollegato da Meta', [
            'tenant_id' => $account->tenant_id,
            'phone_number_id' => $account->phone_number_id,
            'reason' => $reason,
        ]);

        app(WaFailureAlertService::class)->notify('wa_account_disconnected', [
            'tenant' => $account->tenant,
            'error_type' => 'account_update',
            'message' => $message,
            'resource' => [
                'phone_number_id' => $account->phone_number_id,
                'display_phone' => $account->display_phone,
                'coexistence' => $account->coexistence,
                'event' => $value['event'] ?? null,
                'disconnection_info' => $value['disconnection_info'] ?? null,
            ],
        ]);

        // Il gestionale smette di mandare promemoria (e l'hub li rifiuta già:
        // il numero non è più "active").
        return $this->deliveries->queue($account->tenant, 'account', [
            'connected' => false,
            'display_phone' => $account->display_phone,
            'reason' => $reason,
            'message' => $message,
        ])->id;
    }

    /**
     * Dopo un cambio di telefono Meta manda ACCOUNT_OFFBOARDED e poi
     * ACCOUNT_RECONNECTED: solo in quel caso il numero torna attivo da solo.
     * Dopo PARTNER_REMOVED serve un nuovo collegamento dalla pagina.
     */
    private function reconnected(WaAccount $account): ?int
    {
        if ($account->status !== WaAccount::STATUS_DISCONNECTED
            || $account->disconnect_reason !== 'ACCOUNT_OFFBOARDED'
            || ! $account->tenant) {
            return null;
        }

        $account->update([
            'status' => WaAccount::STATUS_ACTIVE,
            'disconnected_at' => null,
            'disconnect_reason' => null,
            'last_error' => null,
        ]);

        Log::info('(WA Webhook) Numero ricollegato', ['tenant_id' => $account->tenant_id, 'phone_number_id' => $account->phone_number_id]);

        return $this->deliveries->queue($account->tenant, 'account', [
            'connected' => true,
            'display_phone' => $account->display_phone,
            'verified_name' => $account->verified_name,
        ])->id;
    }

    /** Si registra solo quello che serve a capire se la sincronizzazione è andata. */
    private function businessAppEvent(string $field, array $value): void
    {
        $phoneNumberId = (string) data_get($value, 'metadata.phone_number_id', '');

        if ($field !== 'history') {
            return;
        }

        foreach ((array) ($value['history'] ?? []) as $chunk) {
            foreach ((array) ($chunk['errors'] ?? []) as $error) {
                $code = (int) data_get($error, 'code');

                Log::info($code === self::HISTORY_DECLINED
                    ? '(WA Webhook) Il ristoratore non ha condiviso la cronologia: nessun problema'
                    : '(WA Webhook) Errore nella sincronizzazione della cronologia', [
                    'phone_number_id' => $phoneNumberId,
                    'code' => $code,
                    'title' => data_get($error, 'title'),
                ]);
            }

            if ((int) data_get($chunk, 'metadata.progress') === 100) {
                Log::info('(WA Webhook) Cronologia sincronizzata', ['phone_number_id' => $phoneNumberId]);
            }
        }
    }

    /**
     * Meta ha approvato, rifiutato o ricategorizzato un template di un
     * ristorante. entry.id è il WABA. Template che non sono nostri: ignorati.
     */
    private function templateUpdate(string $wabaId, string $field, array $value): ?int
    {
        $metaId = (string) ($value['message_template_id'] ?? '');

        $template = WaTemplate::query()
            ->whereHas('account', fn ($q) => $q->where('waba_id', $wabaId))
            ->where(fn ($q) => $q->where('meta_id', $metaId)->orWhere(fn ($q) => $q
                ->where('name', (string) ($value['message_template_name'] ?? ''))
                ->where('language', (string) ($value['message_template_language'] ?? ''))))
            ->first();

        if (! $template || ($field === 'message_template_status_update' && empty($value['event']))) {
            return null;
        }

        if ($metaId !== '' && ! $template->meta_id) {
            $template->update(['meta_id' => $metaId]);
        }

        $delivery = $field === 'template_category_update'
            ? $this->templates->applyStatus($template, $template->status, (string) ($value['new_category'] ?? ''))
            : $this->templates->applyStatus($template, (string) ($value['event'] ?? ''), null, $value['reason'] ?? null);

        return $delivery?->id;
    }

    /** @return int[] */
    private function platform(array $value): array
    {
        $ids = [];
        $names = collect($value['contacts'] ?? [])
            ->mapWithKeys(fn ($contact) => [(string) ($contact['wa_id'] ?? '') => data_get($contact, 'profile.name')]);

        foreach ((array) ($value['messages'] ?? []) as $message) {
            $contextId = data_get($message, 'context.id');
            $sent = $contextId ? WaMessage::with('tenant')->where('wa_message_id', $contextId)->first() : null;

            // Il ristoratore ha scritto senza citare un nostro messaggio: non
            // c'è nulla da fare oltre ad aprire la finestra (fatto sopra).
            if (! $sent || ! $sent->tenant) {
                Log::info('(WA Webhook) Messaggio sul numero di piattaforma senza riferimento', [
                    'from' => $message['from'] ?? null,
                    'context_id' => $contextId,
                ]);

                continue;
            }

            $ids[] = $this->deliveries->queue($sent->tenant, 'platform-reply', [
                'ref' => $sent->ref,
                'replied_to' => $contextId,
                'from' => (string) ($message['from'] ?? ''),
                'name' => $names[(string) ($message['from'] ?? '')] ?? null,
                'message' => $message,
            ])->id;
        }

        return $ids;
    }

    /**
     * Se il ristoratore collega lo stesso numero su cui riceve i nostri avvisi
     * (app WhatsApp Business), ogni avviso rientra come messaggio di un cliente
     * e ne genera un altro, all'infinito: qui si scarta. Null se non resta niente.
     */
    private function withoutPlatformMessages(array $value): ?array
    {
        $platform = preg_replace('/\D+/', '', (string) config('whatsapp.platform.phone'));

        if ($platform === '' || empty($value['messages'])) {
            return $value;
        }

        $value['messages'] = array_values(array_filter(
            (array) $value['messages'],
            fn ($message) => (string) ($message['from'] ?? '') !== $platform,
        ));

        return $value['messages'] === [] && empty($value['statuses']) ? null : $value;
    }

    private function trackStatuses(string $phoneNumberId, array $statuses): void
    {
        foreach ($statuses as $status) {
            $waMessageId = $status['id'] ?? null;
            $state = $status['status'] ?? null;

            if (! $waMessageId || ! in_array($state, ['sent', 'delivered', 'read', 'failed'], true)) {
                continue;
            }

            $sent = WaMessage::with('tenant')->where('wa_message_id', $waMessageId)->first();

            if (! $sent) {
                continue;
            }

            if ($state !== 'failed') {
                // Le ricevute possono arrivare in disordine: non si torna indietro.
                $order = ['sent' => 1, 'delivered' => 2, 'read' => 3];

                if (($order[$state] ?? 0) > ($order[$sent->status] ?? 0)) {
                    $sent->update(['status' => $state]);
                }

                continue;
            }

            $errors = (array) ($status['errors'] ?? []);
            $sent->update(['status' => 'failed', 'error' => json_encode($errors)]);

            foreach ($errors as $error) {
                if (in_array((int) data_get($error, 'code'), CloudApi::WINDOW_ERRORS, true)) {
                    $this->window->close($phoneNumberId, (string) ($status['recipient_id'] ?? ''));
                }
            }

            // Le notifiche ai ristoratori sono il cuore del servizio: se non
            // arrivano, lo deve sapere qualcuno.
            if ($sent->channel === WaMessage::CHANNEL_PLATFORM) {
                app(WaFailureAlertService::class)->notify('wa_delivery', [
                    'tenant' => $sent->tenant,
                    'wa_id' => $waMessageId,
                    'error_type' => 'whatsapp_delivery_failed',
                    'message' => collect($errors)->map(fn ($e) => trim('[' . data_get($e, 'code') . '] ' . (data_get($e, 'title') ?? data_get($e, 'message'))))->implode(' | ') ?: 'Consegna fallita',
                    'resource' => ['recipient' => $status['recipient_id'] ?? null, 'ref' => $sent->ref],
                ]);
            }
        }
    }
}
