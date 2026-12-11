<?php

namespace App\Services\Whatsapp;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Le chiamate server-to-server verso Meta sui numeri dei ristoranti:
 * chiusura dell'Embedded Signup e gestione dei template.
 * Ogni metodo lancia MetaGraphException col messaggio di Meta se qualcosa va storto.
 */
class MetaGraph
{
    private function url(string $path): string
    {
        return 'https://graph.facebook.com/' . config('whatsapp.graph_version') . '/' . ltrim($path, '/');
    }

    /** Il code del popup vale 30 secondi: va scambiato subito col token del ristorante. */
    public function exchangeCode(string $code): string
    {
        $response = Http::acceptJson()->timeout(15)->get($this->url('oauth/access_token'), [
            'client_id' => config('whatsapp.app_id'),
            'client_secret' => config('whatsapp.app_secret'),
            'code' => $code,
        ]);

        $token = data_get($this->ok($response, 'scambio del codice'), 'access_token');

        if (! $token) {
            throw new MetaGraphException('Meta non ha restituito il token del ristorante.');
        }

        return (string) $token;
    }

    /** Senza questa chiamata i webhook del numero del ristorante non arrivano a /webhook/wa. */
    public function subscribeApp(string $wabaId, string $token): void
    {
        $this->ok(Http::withToken($token)->acceptJson()->timeout(15)->post($this->url($wabaId . '/subscribed_apps')), 'iscrizione ai webhook');
    }

    public function registerPhone(string $phoneNumberId, string $pin, string $token): void
    {
        $this->ok(Http::withToken($token)->acceptJson()->timeout(20)->post($this->url($phoneNumberId . '/register'), [
            'messaging_product' => 'whatsapp',
            'pin' => $pin,
        ]), 'registrazione del numero');
    }

    /**
     * is_on_biz_app = il numero è anche nell'app WhatsApp Business (coexistence):
     * è già registrato e non va passato da /register.
     *
     * @return array{display_phone: ?string, verified_name: ?string, is_on_biz_app: bool}
     */
    public function phoneInfo(string $phoneNumberId, string $token): array
    {
        $json = $this->ok(Http::withToken($token)->acceptJson()->timeout(15)->get($this->url($phoneNumberId), [
            'fields' => 'display_phone_number,verified_name,is_on_biz_app,platform_type',
        ]), 'lettura del numero');

        return [
            'display_phone' => $json['display_phone_number'] ?? null,
            'verified_name' => $json['verified_name'] ?? null,
            'is_on_biz_app' => (bool) ($json['is_on_biz_app'] ?? false),
        ];
    }

    /**
     * Sincronizzazione di un numero in coexistence: "smb_app_state_sync"
     * (contatti) e poi "history" (cronologia). Ognuna si fa una volta sola,
     * entro 24 ore dal collegamento, altrimenti Meta scollega il numero.
     * I dati arrivano dopo, via webhook; qui torna solo il request_id.
     */
    public function syncAppData(string $phoneNumberId, string $syncType, string $token): ?string
    {
        $json = $this->ok(Http::withToken($token)->acceptJson()->timeout(20)->post($this->url($phoneNumberId . '/smb_app_data'), [
            'messaging_product' => 'whatsapp',
            'sync_type' => $syncType,
        ]), 'sincronizzazione ' . $syncType);

        return isset($json['request_id']) ? (string) $json['request_id'] : null;
    }

    /**
     * I template appartengono al WABA del ristorante: vanno creati su ognuno.
     *
     * @return ?array{id: ?string, status: ?string, category: ?string} null se
     *         esiste già un template con questo nome e lingua (ricollegamento)
     */
    public function createTemplate(string $wabaId, array $template, string $token): ?array
    {
        $response = Http::withToken($token)->acceptJson()->timeout(15)
            ->post($this->url($wabaId . '/message_templates'), $template);

        if ($response->successful()) {
            return [
                'id' => isset($response['id']) ? (string) $response['id'] : null,
                'status' => $response['status'] ?? null,
                'category' => $response['category'] ?? null,
            ];
        }

        $message = (string) data_get($response->json(), 'error.error_user_msg', data_get($response->json(), 'error.message', ''));

        // 2388023/2388024: esiste già un template con questo nome e lingua.
        if (in_array((int) data_get($response->json(), 'error.error_subcode'), [2388023, 2388024], true)
            || str_contains(strtolower($message), 'already exists')) {
            return null;
        }

        $this->ok($response, 'creazione del template ' . ($template['name'] ?? '') . ' (' . ($template['language'] ?? '') . ')');

        return null;
    }

    /**
     * I template del WABA il cui nome inizia con $prefix, con stato e testo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function templates(string $wabaId, string $token, string $prefix): array
    {
        $json = $this->ok(Http::withToken($token)->acceptJson()->timeout(20)->get($this->url($wabaId . '/message_templates'), [
            'fields' => 'id,name,language,status,category,components,rejected_reason',
            'name' => $prefix,
            'limit' => 100,
        ]), 'lettura dei template');

        return array_values(array_filter(
            (array) ($json['data'] ?? []),
            fn ($template) => str_starts_with((string) ($template['name'] ?? ''), $prefix),
        ));
    }

    /**
     * Carica una foto per l'esempio di un template (Resumable Upload API):
     * Meta vuole un "handle", non un indirizzo.
     */
    public function uploadHeaderImage(string $bytes, string $mimeType, string $token): string
    {
        $session = $this->ok(Http::withToken($token)->acceptJson()->timeout(15)
            ->post($this->url(config('whatsapp.app_id') . '/uploads') . '?' . http_build_query([
                'file_name' => 'promo.' . ($mimeType === 'image/png' ? 'png' : 'jpg'),
                'file_length' => strlen($bytes),
                'file_type' => $mimeType,
            ])), 'avvio del caricamento della foto');

        $uploaded = $this->ok(Http::withHeaders(['Authorization' => 'OAuth ' . $token, 'file_offset' => '0'])
            ->acceptJson()->timeout(60)
            ->withBody($bytes, $mimeType)
            ->post($this->url((string) ($session['id'] ?? ''))), 'caricamento della foto');

        if (empty($uploaded['h'])) {
            throw new MetaGraphException('Errore Meta durante il caricamento della foto: nessun riferimento restituito.');
        }

        return (string) $uploaded['h'];
    }

    /** Un template ancora in attesa che si sostituisce: si toglie da Meta, se c'è. */
    public function deleteTemplate(string $wabaId, string $name, ?string $metaId, string $token): void
    {
        $query = array_filter(['name' => $name, 'hsm_id' => $metaId]);

        $this->ok(Http::withToken($token)->acceptJson()->timeout(15)
            ->delete($this->url($wabaId . '/message_templates') . '?' . http_build_query($query)), 'eliminazione del template ' . $name);
    }

    private function ok(Response $response, string $step): array
    {
        if ($response->successful()) {
            return (array) $response->json();
        }

        $message = data_get($response->json(), 'error.error_user_msg')
            ?? data_get($response->json(), 'error.message')
            ?? 'HTTP ' . $response->status();

        throw new MetaGraphException("Errore Meta durante {$step}: {$message}");
    }
}
