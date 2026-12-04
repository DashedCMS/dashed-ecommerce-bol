<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Throwable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedCore\Notifications\AdminNotifier;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceCore\Models\OrderLog;
use Illuminate\Http\Client\ConnectionException;
use Dashed\DashedEcommerceBol\Models\BolInvoiceUpload;
use Dashed\DashedEcommerceBol\Mail\AdminBolInvoiceAbandonedMail;

/**
 * Uploadt een factuur naar Bol, alleen als de klant er daar om vroeg. Een
 * upload is niet terug te draaien: per zending hooguit één geslaagde, en bij
 * twijfel (time-out, serverfout) kijkt een mens.
 */
class BolInvoiceUploader
{
    public const MAX_ATTEMPTS = 12;

    /** Een claim die zo lang blijft staan is van een omgevallen proces. */
    public const STALE_CLAIM_MINUTES = 30;

    /** Zo lang mag Bol over de verwerking doen. */
    public const PROCESS_TIMEOUT_HOURS = 24;

    private const PAGE_SIZE = 50;

    private const MAX_PAGES = 20;

    public static function run(string $siteId): void
    {
        if (! BolInvoiceSettings::uploadEnabled($siteId) || ! Bol::hasCredentials($siteId)) {
            return;
        }

        self::closeStaleClaims($siteId);

        if (! $token = self::token($siteId)) {
            return;
        }

        self::checkSubmitted($siteId, $token);

        $open = self::fetchRequests($token, 'OPEN');
        if ($open === null) {
            return;
        }

        foreach ($open as $request) {
            self::register($siteId, $request);
        }

        $due = self::dueQuery($siteId)->orderBy('id')->get();
        if ($due->isEmpty()) {
            return;
        }

        $listed = self::shipmentIds($open);
        $complete = true;

        // Na een afkeuring staat het verzoek bij Bol onder de uploadfouten.
        if ($due->contains(fn (BolInvoiceUpload $upload) => $upload->attempts > 0)) {
            $errors = self::fetchRequests($token, 'UPLOAD_ERROR');
            $complete = $errors !== null;
            $listed = array_merge($listed, self::shipmentIds($errors ?? []));
        }

        foreach ($due as $upload) {
            if (in_array($upload->shipment_id, $listed, true)) {
                self::attempt($upload, $token);
            } elseif ($complete) {
                $upload->update(['status' => BolInvoiceUpload::STATUS_WITHDRAWN, 'next_attempt_at' => null]);
            }
        }
    }

    /**
     * Met de hand opnieuw, na controle bij Bol. Alleen na opgeven of een
     * onduidelijke uitkomst; wat Bol al heeft gaat nooit nog een keer.
     */
    public static function retry(BolInvoiceUpload $upload): bool
    {
        if (! in_array($upload->status, BolInvoiceUpload::RETRYABLE_BY_HAND, true)) {
            return false;
        }

        $upload->update([
            'status' => BolInvoiceUpload::STATUS_PENDING,
            'attempts' => 0,
            'next_attempt_at' => null,
            'process_status_id' => null,
            'claimed_at' => null,
            'error' => null,
        ]);

        self::run($upload->site_id);

        return true;
    }

    private static function token(string $siteId): ?string
    {
        Bol::refreshToken($siteId);

        return Customsetting::get('bol_access_token', $siteId) ?: null;
    }

    private static function client(string $token)
    {
        return Http::withToken($token)->accept('application/vnd.retailer.v10+json')->timeout(60);
    }

    /** @return array<int, array<string, mixed>>|null  null als Bol niet antwoordde. */
    private static function fetchRequests(string $token, string $state): ?array
    {
        $requests = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            try {
                $response = self::client($token)->get(Bol::APIURL . '/retailer/shipments/invoices/requests', ['state' => $state, 'page' => $page]);
            } catch (ConnectionException $e) {
                Log::warning('Bol factuurverzoeken ophalen mislukt: ' . $e->getMessage());

                return null;
            }

            usleep(Bol::REQUEST_THROTTLE_MICROSECONDS);

            if (! $response->successful()) {
                Log::warning('Bol factuurverzoeken ophalen mislukt: HTTP ' . $response->status());

                return null;
            }

            $batch = (array) ($response->json('invoiceRequests') ?? []);
            $requests = array_merge($requests, $batch);

            if (count($batch) < self::PAGE_SIZE) {
                break;
            }
        }

        return $requests;
    }

    /** @return array<int, string> */
    private static function shipmentIds(array $requests): array
    {
        return array_values(array_filter(array_map(fn ($request) => (string) ($request['shipmentId'] ?? ''), $requests)));
    }

    /** @param  array<string, mixed>  $request */
    private static function register(string $siteId, array $request): void
    {
        $shipmentId = (string) ($request['shipmentId'] ?? '');
        if ($shipmentId === '') {
            return;
        }

        $bolOrderId = (string) ($request['orderId'] ?? '') ?: null;

        $upload = BolInvoiceUpload::query()->firstOrCreate(['shipment_id' => $shipmentId], [
            'site_id' => $siteId,
            'bol_order_id' => $bolOrderId,
            'order_id' => self::findOrderId($bolOrderId),
            'status' => BolInvoiceUpload::STATUS_PENDING,
        ]);

        if (! $upload->wasRecentlyCreated && $upload->status === BolInvoiceUpload::STATUS_WITHDRAWN) {
            $upload->update(['status' => BolInvoiceUpload::STATUS_PENDING]);
        }

        if (! $upload->order_id && ($orderId = self::findOrderId($upload->bol_order_id))) {
            $upload->update(['order_id' => $orderId]);
        }
    }

    private static function findOrderId(?string $bolOrderId): ?int
    {
        // Bij een vervangende order met hetzelfde Bol-nummer gaat de betaalde voor.
        return $bolOrderId
            ? Order::query()
                ->where('bol_order_id', $bolOrderId)
                ->whereNull('credit_for_order_id')
                ->orderByRaw("status = 'paid' desc")
                ->orderByDesc('id')
                ->value('id')
            : null;
    }

    private static function dueQuery(string $siteId)
    {
        return BolInvoiceUpload::query()
            ->where('site_id', $siteId)
            ->where('status', BolInvoiceUpload::STATUS_PENDING)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }

    private static function attempt(BolInvoiceUpload $upload, string $token): void
    {
        $claimed = BolInvoiceUpload::query()
            ->whereKey($upload->id)
            ->where('status', BolInvoiceUpload::STATUS_PENDING)
            ->update(['status' => BolInvoiceUpload::STATUS_UPLOADING, 'claimed_at' => now()]);

        if (! $claimed) {
            return;
        }

        $upload->refresh();
        $order = $upload->order;

        if (! $order) {
            self::fail($upload, __('Geen bestelling gevonden voor Bol-bestelling :id.', ['id' => $upload->bol_order_id ?: '?']));

            return;
        }

        if ($reason = BolInvoiceEligibility::cancelledReason($order)) {
            self::giveUp($upload, $reason);

            return;
        }

        if (! BolInvoiceEligibility::shippedAt($order)) {
            self::fail($upload, __('Nog geen verzenddatum bekend.'));

            return;
        }

        try {
            $pdf = BolInvoicePdf::forOrder($order);
            $order->refresh();
        } catch (Throwable $e) {
            report($e);
            self::fail($upload, $e->getMessage());

            return;
        }

        if (strlen($pdf) > BolInvoicePdf::MAX_UPLOAD_BYTES) {
            self::giveUp($upload, __('De factuur is groter dan 2 MB, dat neemt Bol niet aan.'));

            return;
        }

        $upload->update(['pdf_path' => BolInvoicePdf::path($order)]);

        try {
            // Bewust zonder retry(): een tweede POST kan een tweede factuur zijn.
            $response = self::client($token)
                ->attach('invoice', $pdf, BolInvoicePdf::filename($order), ['Content-Type' => 'application/pdf'])
                ->post(Bol::APIURL . '/retailer/shipments/invoices/' . rawurlencode($upload->shipment_id));
        } catch (ConnectionException $e) {
            // Geen verbinding gekregen (DNS, geweigerd): dan is er niets verstuurd.
            preg_match('/cURL error (6|7)\b/', $e->getMessage())
                ? self::fail($upload, $e->getMessage())
                : self::unknown($upload, $e->getMessage());

            return;
        } catch (Throwable $e) {
            report($e);
            self::unknown($upload, $e->getMessage());

            return;
        }

        usleep(Bol::REQUEST_THROTTLE_MICROSECONDS);

        if ($response->successful()) {
            $upload->update([
                'status' => BolInvoiceUpload::STATUS_SUBMITTED,
                'process_status_id' => $response->json('processStatusId'),
                'uploaded_at' => now(),
                'next_attempt_at' => null,
                'error' => null,
            ]);
            OrderLog::createLog($order->id, 'order.bol.invoice.uploaded', __('Factuur geüpload naar Bol voor zending :zending.', ['zending' => $upload->shipment_id]));

            return;
        }

        $message = 'HTTP ' . $response->status() . ': ' . ($response->json('detail') ?: $response->json('title') ?: __('onbekende fout'));

        // Een 4xx is een duidelijke weigering; bij al het andere kan Bol het bestand toch hebben.
        $response->clientError() ? self::fail($upload, $message) : self::unknown($upload, $message);
    }

    private static function checkSubmitted(string $siteId, string $token): void
    {
        $submitted = BolInvoiceUpload::query()
            ->where('site_id', $siteId)
            ->where('status', BolInvoiceUpload::STATUS_SUBMITTED)
            ->get();

        foreach ($submitted as $upload) {
            $response = null;

            if ($upload->process_status_id) {
                try {
                    $response = self::client($token)->get(Bol::APIURL . '/shared/process-status/' . rawurlencode($upload->process_status_id));
                } catch (ConnectionException $e) {
                    Log::warning('Bol process-status ophalen mislukt: ' . $e->getMessage());
                }

                usleep(Bol::REQUEST_THROTTLE_MICROSECONDS);
            }

            $status = $response?->successful() ? $response->json('status') : null;

            if ($status === 'SUCCESS') {
                $upload->update(['status' => BolInvoiceUpload::STATUS_SUCCESS, 'completed_at' => now(), 'error' => null]);
            } elseif ($status === 'FAILURE') {
                self::fail($upload, __('Bol keurde de factuur af: :fout', ['fout' => $response->json('errorMessage') ?: __('onbekende fout')]));
            } elseif ($status === 'TIMEOUT') {
                self::unknown($upload, __('Bol kreeg de verwerking niet op tijd af.'));
            } elseif (! $upload->uploaded_at || $upload->uploaded_at->lt(now()->subHours(self::PROCESS_TIMEOUT_HOURS))) {
                self::unknown($upload, __('Bol meldde na :uren uur nog geen uitkomst.', ['uren' => self::PROCESS_TIMEOUT_HOURS]));
            }
        }
    }

    private static function closeStaleClaims(string $siteId): void
    {
        BolInvoiceUpload::query()
            ->where('site_id', $siteId)
            ->where('status', BolInvoiceUpload::STATUS_UPLOADING)
            ->where('claimed_at', '<', now()->subMinutes(self::STALE_CLAIM_MINUTES))
            ->get()
            ->each(fn (BolInvoiceUpload $upload) => self::unknown($upload, __('De upload is halverwege afgebroken.')));
    }

    /** Zeker niet aangekomen: later opnieuw, met oplopende tussenpoos. */
    private static function fail(BolInvoiceUpload $upload, string $message): void
    {
        $attempts = $upload->attempts + 1;
        $upload->attempts = $attempts;

        if ($attempts >= self::MAX_ATTEMPTS) {
            self::giveUp($upload, $message);

            return;
        }

        $changed = $upload->error !== $message;
        $minutes = Bol::SHIPMENT_BACKOFF_MINUTES[min($attempts, count(Bol::SHIPMENT_BACKOFF_MINUTES)) - 1];

        $upload->fill([
            'status' => BolInvoiceUpload::STATUS_PENDING,
            'process_status_id' => null,
            'next_attempt_at' => now()->addMinutes($minutes),
            'error' => $message,
        ])->save();

        if ($changed && $upload->order_id) {
            OrderLog::createLog($upload->order_id, 'order.bol.invoice.upload-failed', __('Factuur uploaden naar Bol mislukt: :fout', ['fout' => $message]));
        }
    }

    private static function unknown(BolInvoiceUpload $upload, string $message): void
    {
        self::giveUp($upload, __('Onduidelijk of Bol de factuur heeft ontvangen: :fout', ['fout' => $message]), BolInvoiceUpload::STATUS_UNKNOWN);
    }

    private static function giveUp(BolInvoiceUpload $upload, string $message, string $status = BolInvoiceUpload::STATUS_ABANDONED): void
    {
        $upload->fill(['status' => $status, 'next_attempt_at' => null, 'error' => $message])->save();

        if ($upload->order_id) {
            OrderLog::createLog($upload->order_id, 'order.bol.invoice.abandoned', __('Factuur uploaden naar Bol opgegeven: :fout', ['fout' => $message]));
        }

        $recipients = BolAdminRecipients::for($upload->site_id);
        if ($recipients !== []) {
            rescue(fn () => AdminNotifier::send(new AdminBolInvoiceAbandonedMail(AdminBolInvoiceAbandonedMail::UPLOAD, $upload->order, $message, $upload), $recipients), null, true);
        }
    }
}
