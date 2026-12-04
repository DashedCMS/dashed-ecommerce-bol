<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Illuminate\Support\Facades\Log;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceBol\Models\BolMailText;

/**
 * De teksten van de factuurmail aan Bol-klanten. Bol verbiedt links naar de
 * eigen winkel (alleen de link naar het artikel op bol komt erbij) en het sturen van een beoordeling (korting, beloning, sterren),
 * dus elke eigen tekst wordt gecontroleerd, bij het opslaan en bij verzenden.
 */
class BolMailTexts
{
    public const FIELDS = ['subject', 'body', 'review_text'];

    /** Plaatshouders die in eigen teksten mogen. */
    public const PLACEHOLDERS = [':name:', ':order:', ':product:', ':shop:'];

    private const DEFAULTS = [
        'nl' => [
            'subject' => 'Je factuur voor je bestelling bij bol (:order:)',
            'body' => "Hoi :name:,\n\nBedankt voor je bestelling bij bol. Je vindt de factuur als bijlage bij deze mail.\n\nHeb je een vraag over je bestelling? Stel hem dan via je bestelling bij bol.",
            'review_text' => 'Wat vind je van :product:? Met een eerlijke beoordeling op bol help je andere kopers. Dat kan via je bestellingen in je bol account.',
            'link_label' => 'Bekijk dit artikel op bol',
            'link_label_named' => 'Bekijk :item: op bol',
            'closing' => 'Groetjes,',
        ],
        'de' => [
            'subject' => 'Deine Rechnung zu deiner Bestellung bei bol (:order:)',
            'body' => "Hallo :name:,\n\ndanke für deine Bestellung bei bol. Die Rechnung findest du im Anhang dieser Mail.\n\nHast du eine Frage zu deiner Bestellung? Dann stell sie über deine Bestellung bei bol.",
            'review_text' => 'Wie findest du :product:? Mit einer ehrlichen Bewertung bei bol hilfst du anderen Käufern. Das geht über deine Bestellungen in deinem bol Konto.',
            'link_label' => 'Diesen Artikel bei bol ansehen',
            'link_label_named' => 'Sieh dir :item: bei bol an',
            'closing' => 'Viele Grüße',
        ],
        'en' => [
            'subject' => 'Your invoice for your order at bol (:order:)',
            'body' => "Hi :name:,\n\nThanks for your order at bol. You will find the invoice attached to this email.\n\nDo you have a question about your order? Please ask it through your order at bol.",
            'review_text' => 'What do you think of :product:? An honest review on bol helps other buyers. You can write one from your orders in your bol account.',
            'link_label' => 'View this item on bol',
            'link_label_named' => 'View :item: on bol',
            'closing' => 'Kind regards,',
        ],
        'fr' => [
            'subject' => 'Votre facture pour votre commande chez bol (:order:)',
            'body' => "Bonjour :name:,\n\nMerci pour votre commande chez bol. Vous trouverez la facture en pièce jointe.\n\nVous avez une question sur votre commande ? Posez-la via votre commande chez bol.",
            'review_text' => "Que pensez-vous de :product: ? Un avis sincère sur bol aide d'autres acheteurs. Vous pouvez le laisser depuis vos commandes dans votre compte bol.",
            'link_label' => 'Voir cet article sur bol',
            'link_label_named' => 'Voir :item: sur bol',
            'closing' => 'Cordialement,',
        ],
    ];

    /** Domeinen, ook zonder http of www, en e-mailadressen. */
    private const LINK_PATTERN = '#https?://|www\.|(?<![\p{L}\p{N}])(?:[\p{L}\p{N}-]+\.)+(?:nl|com|de|be|fr|eu|net|org|shop|store|online|io|info|biz|nu|co|uk|at|ch|lu|es|it|pl|dk|se|app|site|me)(?![\p{L}\p{N}])#iu';

    /** Woorden over beloning, korting of sterren, in nl, de, en en fr. */
    private const FORBIDDEN_PATTERN = '#[★☆⭐]|\p{L}*sterren\p{L}*|\p{L}*sterne\p{L}*|(?<!\p{L})(?:'
        . 'korting\p{L}*|actiecode\p{L}*|beloning\p{L}*|beloon\p{L}*|vergoeding\p{L}*|cadeau\p{L}*|gratis|tegoed\p{L}*|waardebon\p{L}*|spaarpunt\p{L}*|punten|winnen|wint(?!\p{L})|win(?!\p{L})|winactie\p{L}*|ster(?!\p{L})|positief|positieve'
        . '|rabatt\p{L}*|gutschein\p{L}*|belohn\p{L}*|prämie\p{L}*|geschenk\p{L}*|kostenlos\p{L}*|stern(?!\p{L})|gewinn\p{L}*|punkte\p{L}*|positiv\p{L}*'
        . '|discount\p{L}*|coupon\p{L}*|voucher\p{L}*|reward\p{L}*|gift\p{L}*|free(?!\p{L})|stars?(?!\p{L})|points(?!\p{L})'
        . '|remise\p{L}*|réduction\p{L}*|code promo|bon d.achat|récompens\p{L}*|gratuit\p{L}*|étoile\p{L}*|gagn\p{L}*'
        . ')#iu';

    /** @return array{subject: string, body: string, review_text: string} */
    public static function defaults(string $locale): array
    {
        return array_intersect_key(self::set($locale), array_flip(self::FIELDS));
    }

    private static function set(string $locale): array
    {
        return self::DEFAULTS[strtolower(substr($locale, 0, 2))] ?? self::DEFAULTS['en'];
    }

    /** Waarom deze tekst niet mag, of null. */
    public static function problem(?string $text, string $locale, string $field): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }

        if (preg_match(self::LINK_PATTERN, $text, $match)) {
            return __('Geen links, domeinnamen of e-mailadressen (gevonden: :woord). Schrijf "bol" zonder punt erachter.', ['woord' => $match[0]]);
        }

        if (preg_match(self::FORBIDDEN_PATTERN, $text, $match)) {
            return __('Bol staat geen woorden over korting, beloning of sterren toe (gevonden: :woord).', ['woord' => $match[0]]);
        }

        if ($field === 'review_text' && str_starts_with(strtolower($locale), 'nl') && mb_stripos($text, 'eerlijke') === false) {
            return __('De vraag om een beoordeling moet het woord "eerlijke" bevatten.');
        }

        return null;
    }

    /**
     * De teksten voor deze bestelling, per veld: eerst de productgroep (op
     * volgorde van de regels), dan de site, anders de standaardtekst.
     *
     * @return array{subject: string, body: string, review_text: ?string, link_label: string, link_label_named: string, closing: string}
     */
    public static function resolve(Order $order, ?string $locale = null): array
    {
        $locale = $locale ?: ($order->locale ?: 'nl');
        $lines = $order->orderProducts()->whereNotNull('bol_id')->with('product')->orderBy('id')->get();
        $groupIds = $lines->map(fn ($line) => $line->product?->product_group_id)->filter()->unique()->values()->all();

        $rows = BolMailText::query()
            ->where('site_id', $order->site_id)
            ->where('locale', $locale)
            ->where(fn ($query) => $query->whereNull('product_group_id')->orWhereIn('product_group_id', $groupIds))
            ->orderBy('id')
            ->get()
            ->sortBy(fn (BolMailText $row) => $row->product_group_id === null ? PHP_INT_MAX : array_search($row->product_group_id, $groupIds))
            ->values();

        $texts = self::set($locale);

        foreach (self::FIELDS as $field) {
            foreach ($rows as $row) {
                if (blank($row->{$field})) {
                    continue;
                }

                if ($problem = self::problem($row->{$field}, $locale, $field)) {
                    Log::warning('Bol mailtekst ' . $row->id . ' (' . $field . ') overgeslagen: ' . $problem);

                    continue;
                }

                $texts[$field] = $row->{$field};

                break;
            }
        }

        if (! BolInvoiceSettings::reviewEnabled($order->site_id)) {
            $texts['review_text'] = null;
        }

        $replace = [
            ':name:' => trim((string) $order->first_name),
            ':order:' => (string) $order->bol_order_id,
            ':product:' => $lines->pluck('name')->unique()->implode(', ') ?: __('je aankoop'),
            ':shop:' => (string) Customsetting::get('site_name', $order->site_id),
        ];

        return array_map(function (?string $text) use ($replace) {
            if ($text === null) {
                return null;
            }

            if ($replace[':name:'] === '') {
                $text = str_replace(' :name:', '', $text);
            }

            return strtr($text, $replace);
        }, $texts);
    }
}
