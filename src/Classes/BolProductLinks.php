<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Throwable;
use Illuminate\Support\Facades\Http;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedEcommerceCore\Models\Order;

/**
 * De productpagina's op bol van de gekochte artikelen, voor in de factuurmail.
 * Alleen adressen op bol.com: een link naar iets anders is niet toegestaan.
 * Lukt het ophalen niet, dan gaat de mail zonder link.
 */
class BolProductLinks
{
    private const URL_PATTERN = '#^https://(www\.)?bol\.com/#';

    /** @return array<int, array{title: string, url: string}> */
    public static function forOrder(Order $order): array
    {
        return rescue(fn () => self::fetch($order), [], true);
    }

    /** @return array<int, array{title: string, url: string}> */
    private static function fetch(Order $order): array
    {
        $siteId = $order->site_id ?: Sites::getActive();
        if (! Bol::hasCredentials($siteId)) {
            return [];
        }

        // De EAN's van Bol zelf: een bundel heet hier anders dan bij Bol.
        $products = collect(Bol::fetchOrder($order)['orderItems'] ?? [])
            ->pluck('product')
            ->filter(fn ($product) => ! empty($product['ean']))
            ->unique('ean');

        $token = Customsetting::get('bol_access_token', $siteId);
        if ($products->isEmpty() || ! $token) {
            return [];
        }

        $belgium = str_starts_with(strtoupper((string) $order->country), 'BE');
        $language = ! $belgium ? 'nl' : (str_starts_with((string) $order->locale, 'fr') ? 'fr-BE' : 'nl-BE');

        $links = [];
        foreach ($products as $product) {
            try {
                $response = Http::withToken($token)
                    ->accept('application/vnd.retailer.v10+json')
                    ->withHeaders(['Accept-Language' => $language])
                    ->timeout(15)
                    ->get(Bol::APIURL . '/retailer/products/' . rawurlencode((string) $product['ean']) . '/placement', [
                        'country-code' => $belgium ? 'BE' : 'NL',
                    ]);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            usleep(Bol::REQUEST_THROTTLE_MICROSECONDS);

            $url = $response->successful() ? (string) $response->json('url') : '';
            if (preg_match(self::URL_PATTERN, $url)) {
                $links[$url] = ['title' => (string) ($product['title'] ?? '') ?: (string) $product['ean'], 'url' => $url];
            }
        }

        return array_values($links);
    }
}
