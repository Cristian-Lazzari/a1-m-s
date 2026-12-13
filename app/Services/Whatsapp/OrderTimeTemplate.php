<?php

namespace App\Services\Whatsapp;

/**
 * Il messaggio che template-pro-be manda al cliente quando il locale anticipa
 * o posticipa l'orario di un ordine da asporto o a domicilio.
 *
 * Il testo è fisso (il ristoratore non lo modifica) e uguale su ogni numero:
 * chi invia sa già l'ordine delle variabili ({nome}, {locale}, {ora_prima},
 * {ora}) e i due pulsanti quick reply, il primo accetta il nuovo orario e il
 * secondo no. Il payload dei pulsanti lo mette chi invia.
 *
 * Categoria UTILITY: avviso su un ordine già fatto, niente frasi promozionali.
 */
class OrderTimeTemplate
{
    public const BASE_NAME = 'cambio_orario_ordine';

    public const PARAMS = ['nome', 'locale', 'ora_prima', 'ora'];

    public const DEFAULTS = [
        'it' => [
            'body' => "Ciao {nome}, {locale} ha spostato l'orario del tuo ordine dalle {ora_prima} alle {ora}.\n\nTi va bene il nuovo orario? Se non ti va bene, l'ordine viene annullato e, se l'hai già pagato, rimborsato.",
            'buttons' => ['Va bene', 'Non mi va bene'],
        ],
        'en' => [
            'body' => "Hi {nome}, {locale} has moved the time of your order from {ora_prima} to {ora}.\n\nIs the new time OK for you? If not, the order will be cancelled and, if you have already paid, refunded.",
            'buttons' => ["That's fine", 'Not OK for me'],
        ],
    ];

    private const EXAMPLES = [
        'it' => ['nome' => 'Luca', 'locale' => 'Pizzeria da Mario', 'ora_prima' => '20:15', 'ora' => '20:45'],
        'en' => ['nome' => 'Luke', 'locale' => 'Pizzeria da Mario', 'ora_prima' => '8:15 PM', 'ora' => '8:45 PM'],
    ];

    /** La richiesta di creazione per POST /{waba}/message_templates. */
    public static function definition(string $language): array
    {
        $text = self::DEFAULTS[$language];
        $body = ReminderTemplate::normalize($text['body']);
        $examples = self::EXAMPLES[$language];

        return [
            'name' => self::BASE_NAME,
            'language' => $language,
            'category' => 'UTILITY',
            'components' => [
                [
                    'type' => 'BODY',
                    'text' => ReminderTemplate::toMeta($body),
                    'example' => ['body_text' => [array_map(fn ($key) => $examples[$key], ReminderTemplate::params($body))]],
                ],
                [
                    'type' => 'BUTTONS',
                    'buttons' => array_map(fn ($label) => ['type' => 'QUICK_REPLY', 'text' => $label], $text['buttons']),
                ],
            ],
        ];
    }
}
