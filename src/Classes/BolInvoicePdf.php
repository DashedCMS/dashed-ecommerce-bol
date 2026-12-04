<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Dashed\DashedCore\Classes\Sites;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceBol\Models\BolOrderDetail;
use Dashed\DashedEcommerceBol\Exceptions\BolInvoiceException;

/**
 * De factuur zoals een Bol-klant en Bol hem krijgen: dezelfde factuurweergave
 * en nummerreeks als altijd, maar zonder bankrekening, betaal-QR en website.
 * De eerste versie wordt privé bewaard en daarna hergebruikt, zodat precies
 * te zien is wat er verstuurd en geüpload is.
 */
class BolInvoicePdf
{
    /** Bol neemt hooguit 2 MB aan. */
    public const MAX_UPLOAD_BYTES = 2_000_000;

    public static function path(Order $order): string
    {
        return 'dashed/bol-invoices/invoice-' . $order->invoice_id . '-' . $order->hash . '.pdf';
    }

    public static function filename(Order $order): string
    {
        return 'factuur-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $order->invoice_id) . '.pdf';
    }

    public static function hasInvoiceNumber(Order $order): bool
    {
        return ! in_array((string) $order->invoice_id, ['', 'PROFORMA', 'RETURN'], true);
    }

    /** De bewaarde kopie, of een nieuwe die meteen bewaard wordt. */
    public static function forOrder(Order $order): string
    {
        return Cache::lock('bol-invoice-pdf:' . $order->id, 120)->block(30, function () use ($order) {
            self::ensureInvoiceNumber($order);

            $disk = Storage::disk('dashed');
            $path = self::path($order);

            if ($disk->exists($path)) {
                return $disk->get($path);
            }

            $contents = self::render($order);
            $disk->put($path, $contents, 'private');

            return $contents;
        });
    }

    /** Een verse PDF, zonder iets te bewaren. */
    public static function render(Order $order): string
    {
        $html = self::html($order);

        return self::inContext($order, function () use ($html): string {
            $pdf = App::make('dompdf.wrapper');
            $pdf->loadHTML($html);

            return $pdf->output();
        });
    }

    public static function html(Order $order): string
    {
        return self::inContext($order, function () use ($order): string {
            $html = View::make('dashed-ecommerce-core::invoices.invoice', [
                'order' => self::invoiceOrder($order),
                'hideShopDetails' => true,
                'deliveryDate' => BolInvoiceEligibility::shippedAt($order),
            ])->render();

            self::assertNoShopDetails($html, $order);

            return $html;
        });
    }

    private static function ensureInvoiceNumber(Order $order): void
    {
        if (! self::hasInvoiceNumber($order)) {
            $order->generateInvoiceId();
        }

        if (! self::hasInvoiceNumber($order)) {
            throw new BolInvoiceException(__('De bestelling heeft nog geen factuurnummer.'));
        }
    }

    /**
     * Bedrijf en btw-nummer van Bol alleen op de kopie voor de weergave: op de
     * order zelf zou het btw-nummer hem in het btw-overzicht als verlegd tellen.
     */
    private static function invoiceOrder(Order $order): Order
    {
        $copy = clone $order;
        $detail = BolOrderDetail::query()->where('order_id', $order->id)->first();

        if ($detail?->company) {
            $copy->company_name = $detail->company;
        }

        if ($detail?->vat_number) {
            $copy->btw_id = $detail->vat_number;
        }

        return $copy;
    }

    /**
     * Vangnet: een project met een eigen factuurweergave (of een oudere
     * ec-core) die hideShopDetails niet kent, mag niets versturen. Een upload
     * bij Bol is niet terug te draaien.
     */
    private static function assertNoShopDetails(string $html, Order $order): void
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(style|script)\b.*?</\1>#si', '', $html)));
        $compact = fn (string $value) => mb_strtoupper((string) preg_replace('/\s+/', '', $value));

        $bank = $compact((string) Customsetting::get('company_bank_number', $order->site_id));
        $url = rtrim(url('/'), '/');
        $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));

        $found = ($bank !== '' && str_contains($compact($text), $bank))
            || str_contains($text, $url)
            || ($host !== '' && str_contains($text, 'www.' . $host))
            || str_contains($html, '<a ')
            || str_contains($html, 'alt="QR"');

        if ($found) {
            throw new BolInvoiceException(__('De factuurweergave toont nog bankrekening, betaal-QR of website. Werk dashed-ecommerce-core of de eigen factuurweergave bij (hideShopDetails).'));
        }
    }

    /** Taal en site van de bestelling, en daarna alles weer zoals het was. */
    private static function inContext(Order $order, callable $callback): mixed
    {
        $locale = app()->getLocale();
        $siteId = Sites::getActive();

        app()->setLocale($order->locale ?: $locale);
        if ($order->site_id) {
            config(['dashed-core.dashed_site_id' => $order->site_id]);
        }

        try {
            return $callback();
        } finally {
            app()->setLocale($locale);
            config(['dashed-core.dashed_site_id' => $siteId]);
        }
    }
}
