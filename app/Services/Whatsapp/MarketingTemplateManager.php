<?php

namespace App\Services\Whatsapp;

use App\Models\WaAccount;
use App\Models\WaDelivery;
use App\Models\WaTemplate;
use App\Services\Tenants\DeliveryService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * I messaggi promozionali di un numero: il ristoratore li propone dal
 * gestionale, Meta li approva (di solito in pochi minuti) e da lì si possono
 * usare in campagne e automazioni. Ogni cambio di stato si comunica al
 * gestionale (endpoint "marketing-templates").
 */
class MarketingTemplateManager
{
    /** Foto in testa: JPEG o PNG fino a 5 MB, come chiede Meta. */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png'];

    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private MetaGraph $meta,
        private DeliveryService $deliveries,
    ) {
    }

    /**
     * @param  ?array<int, array{text: string, url: string}> $links  i pulsanti scelti dal ristoratore;
     *         null = gestionale non aggiornato: un link e il pulsante per non ricevere più promozioni
     * @return array{ok: bool, errors: string[], template: ?WaTemplate}
     */
    public function propose(WaAccount $account, string $title, string $language, string $body, ?string $imageUrl, ?string $linkText, ?string $linkUrl, ?string $stopText, ?array $links = null): array
    {
        $linkText = filled($linkText) ? $linkText : null;
        $linkUrl = $linkText !== null ? $linkUrl : null;
        $stopText = filled($stopText) ? trim($stopText) : MarketingTemplate::DEFAULT_STOP[$language];

        $errors = $links === null
            ? MarketingTemplate::validate($body, $linkText, $linkUrl, $stopText)
            : MarketingTemplate::validateLinks($body, $links);

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'template' => null];
        }

        $buttons = $links === null
            ? MarketingTemplate::buttons($linkText, $linkUrl, $stopText)
            : MarketingTemplate::linkButtons($links);

        try {
            $handle = $imageUrl ? $this->uploadImage($imageUrl, $account->token) : null;
            $name = $this->nextName($account, $title, $language);
            $created = $this->meta->createTemplate(
                $account->waba_id,
                MarketingTemplate::build($name, $language, $body, $handle, $buttons),
                $account->token,
            );
        } catch (MetaGraphException|MarketingImageException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()], 'template' => null];
        }

        $body = ReminderTemplate::normalize($body);
        $template = WaTemplate::create([
            'wa_account_id' => $account->id,
            'kind' => WaTemplate::KIND_MARKETING,
            'name' => $name,
            'language' => $language,
            'meta_id' => $created['id'] ?? null,
            'status' => strtoupper((string) ($created['status'] ?? WaTemplate::PENDING)),
            'category' => isset($created['category']) ? strtoupper((string) $created['category']) : null,
            'body' => $body,
            'header' => $handle ? ['type' => 'IMAGE'] : null,
            'params' => ReminderTemplate::params($body),
            'buttons' => $buttons,
        ]);

        return ['ok' => true, 'errors' => [], 'template' => $template];
    }

    /** Toglie un messaggio da Meta e dall'hub. */
    public function delete(WaAccount $account, string $name): bool
    {
        $template = $account->marketingTemplates()->where('name', $name)->first();

        if (! $template) {
            return false;
        }

        try {
            $this->meta->deleteTemplate($account->waba_id, $template->name, $template->meta_id, $account->token);
        } catch (MetaGraphException $e) {
            Log::info('(WA Marketing) Messaggio non eliminato da Meta', ['name' => $name, 'error' => $e->getMessage()]);
        }

        $template->delete();

        return true;
    }

    /** Allinea gli stati con Meta (pulsante "Aggiorna" e comando wa:sync-templates). */
    public function sync(WaAccount $account): void
    {
        $remote = collect($this->meta->templates($account->waba_id, $account->token, MarketingTemplate::PREFIX))
            ->keyBy(fn ($item) => $item['name'] . '|' . ($item['language'] ?? ''));

        foreach ($account->marketingTemplates()->get() as $template) {
            $item = $remote->get($template->name . '|' . $template->language);

            if (! $item) {
                continue;
            }

            $template->fill(array_filter([
                'meta_id' => $template->meta_id ?: (string) $item['id'],
                'status' => strtoupper((string) ($item['status'] ?? $template->status)),
                'category' => isset($item['category']) ? strtoupper((string) $item['category']) : null,
            ]));
            $template->reason = $template->status === WaTemplate::REJECTED
                ? MarketingTemplate::reasonText($item['rejected_reason'] ?? null)
                : null;
            $template->save();
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function payload(WaAccount $account): array
    {
        return $account->marketingTemplates()
            ->orderByDesc('id')
            ->get()
            ->map(fn (WaTemplate $template) => $template->toTenantArray())
            ->all();
    }

    public function notify(WaAccount $account, bool $queue = false): ?WaDelivery
    {
        if (! $account->tenant) {
            return null;
        }

        $payload = ['templates' => $this->payload($account)];

        return $queue
            ? $this->deliveries->queue($account->tenant, 'marketing-templates', $payload)
            : $this->deliveries->deliver($account->tenant, 'marketing-templates', $payload);
    }

    /** Scarica la foto dal gestionale e la carica su Meta come esempio del template. */
    private function uploadImage(string $url, string $token): string
    {
        if (! str_starts_with($url, 'https://')) {
            throw new MarketingImageException('La foto deve essere su un indirizzo https.');
        }

        $response = Http::timeout(20)->get($url);
        $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $bytes = $response->body();

        if (! $response->successful() || $bytes === '') {
            throw new MarketingImageException('Non riesco a scaricare la foto dal gestionale.');
        }

        if (! in_array($type, self::IMAGE_TYPES, true)) {
            throw new MarketingImageException('La foto deve essere JPG o PNG.');
        }

        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new MarketingImageException('La foto è troppo grande: al massimo 5 MB.');
        }

        return $this->meta->uploadHeaderImage($bytes, $type, $token);
    }

    private function nextName(WaAccount $account, string $title, string $language): string
    {
        $base = MarketingTemplate::PREFIX . MarketingTemplate::slug($title) . '_' . $language;
        $version = 1;

        do {
            $name = $base . '_' . $version++;
        } while (WaTemplate::where('wa_account_id', $account->id)->where('name', $name)->exists());

        return $name;
    }
}
