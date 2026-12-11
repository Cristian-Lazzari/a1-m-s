<?php

namespace App\Services\Whatsapp;

/**
 * Il testo di un messaggio promozionale (categoria MARKETING di Meta).
 *
 * Il ristoratore scrive il testo con al più la variabile {nome}; sotto ci sono
 * sempre il pulsante per non ricevere più promozioni e, se vuole, un pulsante
 * con il link alla promozione. In testa può esserci una foto.
 *
 * Il link ha una parte fissa (l'indirizzo di tracciamento del gestionale) e
 * una parte che cambia per ogni cliente ({{1}} di Meta): così i clic si
 * contano per cliente.
 */
class MarketingTemplate
{
    public const PREFIX = 'promo_';

    public const MAX_BODY = 1024;

    public const MAX_BUTTON = 25;

    public const VARIABLES = ['nome'];

    public const LANGUAGES = ['it', 'en'];

    public const DEFAULT_STOP = ['it' => 'Stop promozioni', 'en' => 'Stop promotions'];

    private const EXAMPLES = ['it' => ['nome' => 'Luca'], 'en' => ['nome' => 'Luke']];

    /**
     * @return string[] i motivi per cui Meta lo rifiuterebbe; vuoto = si può proporre
     */
    public static function validate(string $body, ?string $linkText, ?string $linkUrl, string $stopText): array
    {
        $errors = [];
        $body = ReminderTemplate::normalize($body);
        $params = ReminderTemplate::params($body);

        if ($body === '') {
            $errors[] = 'Il testo è vuoto.';
        }

        if (mb_strlen($body) > self::MAX_BODY) {
            $errors[] = 'Il testo è troppo lungo: al massimo ' . self::MAX_BODY . ' caratteri.';
        }

        if (str_contains($body, '{{') || str_contains($body, '}}')) {
            $errors[] = 'Usa la variabile con una graffa sola: {nome}.';
        }

        $unknown = array_values(array_diff(array_unique($params), self::VARIABLES));

        if ($unknown !== []) {
            $errors[] = 'Variabili sconosciute: ' . implode(', ', array_map(fn ($k) => '{' . $k . '}', $unknown)) . '. Puoi usare solo {nome}.';
        }

        if (count($params) > count(array_unique($params))) {
            $errors[] = 'La variabile {nome} si può usare una volta sola.';
        }

        if ($body !== '' && preg_match('/^\{[\pL_]+\}/u', $body)) {
            $errors[] = 'Il testo non può iniziare con una variabile: scrivi prima qualcosa, per esempio "Ciao {nome}".';
        }

        if ($body !== '' && preg_match('/\{[\pL_]+\}$/u', $body)) {
            $errors[] = 'Il testo non può finire con una variabile: aggiungi qualcosa dopo, anche solo un punto.';
        }

        foreach (['del link' => $linkText, 'per non ricevere più promozioni' => $stopText] as $which => $label) {
            if ($label === null) {
                continue;
            }

            $label = trim($label);

            if ($label === '') {
                $errors[] = "Il pulsante {$which} è vuoto.";
            } elseif (mb_strlen($label) > self::MAX_BUTTON) {
                $errors[] = "Il pulsante {$which} è troppo lungo: al massimo " . self::MAX_BUTTON . ' caratteri.';
            } elseif (preg_match('/[\r\n{}]/u', $label)) {
                $errors[] = "Il pulsante {$which} non può contenere a capo o variabili.";
            }
        }

        if ($linkText !== null && ! self::validUrl($linkUrl)) {
            $errors[] = 'Il link del pulsante deve essere un indirizzo https.';
        }

        return $errors;
    }

    /** @param  ?string $headerHandle  la foto caricata su Meta, se c'è */
    public static function definition(string $name, string $language, string $body, ?string $headerHandle, ?string $linkText, ?string $linkUrl, string $stopText): array
    {
        $body = ReminderTemplate::normalize($body);
        $examples = self::EXAMPLES[$language] ?? self::EXAMPLES['en'];
        $components = [];

        if ($headerHandle) {
            $components[] = ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => [$headerHandle]]];
        }

        $bodyComponent = ['type' => 'BODY', 'text' => ReminderTemplate::toMeta($body)];
        $params = ReminderTemplate::params($body);

        if ($params !== []) {
            $bodyComponent['example'] = ['body_text' => [array_map(fn ($key) => $examples[$key] ?? $key, $params)]];
        }

        $components[] = $bodyComponent;
        $buttons = [];

        if ($linkText !== null) {
            $buttons[] = [
                'type' => 'URL',
                'text' => trim($linkText),
                'url' => $linkUrl . '{{1}}',
                'example' => [$linkUrl . 'esempio'],
            ];
        }

        $buttons[] = ['type' => 'QUICK_REPLY', 'text' => trim($stopText)];
        $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];

        return [
            'name' => $name,
            'language' => $language,
            'category' => 'MARKETING',
            'components' => $components,
        ];
    }

    /** I pulsanti come li salva l'hub e li legge il gestionale. */
    public static function buttons(?string $linkText, ?string $linkUrl, string $stopText): array
    {
        $buttons = [];

        if ($linkText !== null) {
            $buttons[] = ['type' => 'URL', 'text' => trim($linkText), 'url' => $linkUrl];
        }

        $buttons[] = ['type' => 'QUICK_REPLY', 'text' => trim($stopText)];

        return $buttons;
    }

    /** Nome su Meta: minuscole, cifre e trattini bassi. */
    public static function slug(string $title): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', \Illuminate\Support\Str::ascii($title)), '_'));

        return substr($slug !== '' ? $slug : 'messaggio', 0, 40);
    }

    public static function reasonText(?string $reason): string
    {
        $reason = strtoupper(trim((string) $reason));

        return match ($reason) {
            '', 'NONE' => 'Meta non ha indicato il motivo.',
            'INVALID_FORMAT' => 'Formato non accettato da Meta: controlla la variabile {nome}, gli a capo e la lunghezza.',
            'TAG_CONTENT_MISMATCH' => 'Meta trova il testo poco chiaro rispetto a quello che promette: dillo in modo semplice e diretto.',
            'SCAM' => 'Meta lo considera ingannevole: evita promesse esagerate e scrivi chiaramente cosa offri.',
            'ABUSIVE_CONTENT' => 'Meta ha trovato contenuti non ammessi nel testo o nella foto.',
            default => 'Rifiutato da Meta (' . $reason . ').',
        };
    }

    private static function validUrl(?string $url): bool
    {
        return is_string($url)
            && str_starts_with($url, 'https://')
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && strlen($url) <= 1900;
    }
}
