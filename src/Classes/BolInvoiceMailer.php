<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Throwable;
use Illuminate\Support\Facades\Mail;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Notifications\AdminNotifier;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceCore\Models\OrderLog;
use Dashed\DashedEcommerceBol\Mail\BolInvoiceMail;
use Illuminate\Database\UniqueConstraintViolationException;
use Dashed\DashedEcommerceBol\Models\BolInvoiceMailLog;
use Dashed\DashedEcommerceBol\Mail\AdminBolInvoiceAbandonedMail;

/**
 * Stuurt Bol-klanten een eigen mail met de factuur, een aantal dagen na
 * verzending. Per bestelling hooguit één keer: eerst claimen, dan versturen.
 */
class BolInvoiceMailer
{
    /** Pogingen zolang de mail nog niet aan de mailserver is aangeboden. */
    public const MAX_ATTEMPTS = 5;

    /** Zoveel dagen na het geplande moment gaat de mail niet meer. */
    public const MAX_DAYS_LATE = 30;

    /** @return array{sent: int, failed: int} */
    public static function sendDue(): array
    {
        $result = ['sent' => 0, 'failed' => 0];

        foreach (Sites::getSites() as $site) {
            self::sendDueForSite($site['id'], $result);
        }

        return $result;
    }

    /** @param  array{sent: int, failed: int}  $result */
    private static function sendDueForSite(string $siteId, array &$result): void
    {
        if (! BolInvoiceSettings::mailEnabled($siteId)) {
            return;
        }

        $since = BolInvoiceSettings::enabledAt($siteId);
        if (! $since) {
            // Buiten het instellingenscherm om aangezet: vanaf nu tellen.
            BolInvoiceSettings::startNow($siteId);

            return;
        }

        $latest = now()->subDays(BolInvoiceSettings::days($siteId));
        $earliest = $latest->copy()->subDays(self::MAX_DAYS_LATE)->max($since);

        $orders = Order::query()
            ->where('site_id', $siteId)
            ->whereNotNull('bol_order_id')
            ->whereNull('credit_for_order_id')
            ->where('status', 'paid')
            ->whereIn('fulfillment_status', Bol::SHIPMENT_SYNC_STATUSES)
            ->whereNotIn('id', BolInvoiceMailLog::query()
                ->where(fn ($query) => $query
                    ->where('status', '!=', BolInvoiceMailLog::STATUS_RETRY)
                    ->orWhere('next_attempt_at', '>', now()))
                ->select('order_id'))
            // Voorselectie; het echte verzendmoment wordt hieronder bepaald.
            ->where(fn ($query) => $query
                ->whereHas('logs', fn ($logs) => $logs->whereIn('tag', BolInvoiceEligibility::SHIPPED_LOG_TAGS)->where('created_at', '>=', $earliest))
                ->orWhereHas('orderProducts', fn ($lines) => $lines->where('bol_shipment_synced_at', '>=', $earliest)))
            ->orderBy('id')
            ->get();

        foreach ($orders as $order) {
            $shippedAt = BolInvoiceEligibility::shippedAt($order);

            if (! $shippedAt || $shippedAt->lt($earliest) || $shippedAt->gt($latest) || BolInvoiceEligibility::mailSkipReason($order)) {
                continue;
            }

            $outcome = self::send($order);
            if ($outcome !== null) {
                $result[$outcome ? 'sent' : 'failed']++;
            }
        }
    }

    /** @return bool|null  null als een ander proces de bestelling al heeft. */
    private static function send(Order $order): ?bool
    {
        $log = self::claim($order);
        if (! $log) {
            return null;
        }

        try {
            $pdf = BolInvoicePdf::forOrder($order);
            $order->refresh();
            $mail = new BolInvoiceMail($order, BolMailTexts::resolve($order), $pdf);
        } catch (Throwable $e) {
            self::failBeforeSending($log, $order, $e);

            return false;
        }

        $log->update(['pdf_path' => BolInvoicePdf::path($order), 'locale' => $order->locale]);

        try {
            if (! Mail::to($order->email)->send($mail)) {
                self::giveUp($log, $order, __('De mail is tegengehouden voor verzending.'));

                return false;
            }
        } catch (Throwable $e) {
            // Niet vast te stellen of de mail toch weg is: nooit opnieuw.
            report($e);
            self::giveUp($log, $order, $e->getMessage());

            return false;
        }

        $log->update(['status' => BolInvoiceMailLog::STATUS_SENT, 'sent_at' => now(), 'error' => null, 'next_attempt_at' => null]);
        OrderLog::createLog($order->id, 'order.bol.invoice-mail.sent', __('Factuurmail naar de Bol-klant verstuurd.'));

        return true;
    }

    private static function claim(Order $order): ?BolInvoiceMailLog
    {
        $log = BolInvoiceMailLog::query()->where('order_id', $order->id)->first();

        if (! $log) {
            try {
                return BolInvoiceMailLog::create([
                    'order_id' => $order->id,
                    'site_id' => $order->site_id,
                    'status' => BolInvoiceMailLog::STATUS_CLAIMED,
                    'claimed_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        }

        $claimed = BolInvoiceMailLog::query()
            ->whereKey($log->id)
            ->where('status', BolInvoiceMailLog::STATUS_RETRY)
            ->where('next_attempt_at', '<=', now())
            ->update(['status' => BolInvoiceMailLog::STATUS_CLAIMED, 'claimed_at' => now()]);

        return $claimed ? $log->refresh() : null;
    }

    private static function failBeforeSending(BolInvoiceMailLog $log, Order $order, Throwable $e): void
    {
        report($e);

        $attempts = $log->attempts + 1;
        $log->attempts = $attempts;

        if ($attempts >= self::MAX_ATTEMPTS) {
            self::giveUp($log, $order, $e->getMessage());

            return;
        }

        $changed = $log->error !== $e->getMessage();
        $minutes = Bol::SHIPMENT_BACKOFF_MINUTES[min($attempts, count(Bol::SHIPMENT_BACKOFF_MINUTES)) - 1];
        $log->fill(['status' => BolInvoiceMailLog::STATUS_RETRY, 'next_attempt_at' => now()->addMinutes($minutes), 'error' => $e->getMessage()])->save();

        if ($changed) {
            OrderLog::createLog($order->id, 'order.bol.invoice-mail.failed', __('Factuurmail aan de Bol-klant nog niet gelukt: :fout', ['fout' => $e->getMessage()]));
        }
    }

    private static function giveUp(BolInvoiceMailLog $log, Order $order, string $reason): void
    {
        $log->fill(['status' => BolInvoiceMailLog::STATUS_FAILED, 'next_attempt_at' => null, 'error' => $reason])->save();

        OrderLog::createLog($order->id, 'order.bol.invoice-mail.failed', __('Factuurmail aan de Bol-klant niet verstuurd, er wordt niet opnieuw geprobeerd: :fout', ['fout' => $reason]));

        $recipients = BolAdminRecipients::for($order->site_id);
        if ($recipients !== []) {
            rescue(fn () => AdminNotifier::send(new AdminBolInvoiceAbandonedMail(AdminBolInvoiceAbandonedMail::MAIL, $order, $reason), $recipients), null, true);
        }
    }
}
