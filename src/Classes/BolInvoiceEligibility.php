<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Carbon\Carbon;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceCore\Models\OrderLog;
use Dashed\DashedEcommerceCore\Models\OrderReturn;

/** Welke Bol-bestellingen krijgen een factuur, en wanneer zijn ze verzonden. */
class BolInvoiceEligibility
{
    public const SHIPPED_LOG_TAGS = [
        'order.changed-fulfillment-status-to-shipped',
        'order.changed-fulfillment-status-to-handled',
    ];

    public const LINES_CANCELLED_TAG = 'order.bol.lines-cancelled';

    /**
     * Het vroegste bewijs van verzending: de eerste statuswissel naar
     * Verzonden of Afgehandeld, of de stempel van de verzendmelding aan Bol.
     * Bewust het vroegste, zodat een oude zending die later nog eens van
     * status wisselt niet als nieuw telt.
     */
    public static function shippedAt(Order $order): ?Carbon
    {
        $moments = array_filter([
            OrderLog::query()->where('order_id', $order->id)->whereIn('tag', self::SHIPPED_LOG_TAGS)->min('created_at'),
            $order->orderProducts()->whereNotNull('bol_id')->min('bol_shipment_synced_at'),
        ]);

        return $moments === [] ? null : collect($moments)->map(fn ($moment) => Carbon::parse($moment))->sort()->first();
    }

    /** Waarom van deze bestelling geen factuur naar de klant of Bol mag, of null. */
    public static function cancelledReason(Order $order): ?string
    {
        if ($order->credit_for_order_id) {
            return __('Dit is een creditorder.');
        }

        if ($order->status !== 'paid') {
            return __('De bestelling staat niet op betaald (status :status).', ['status' => $order->status]);
        }

        // De factuur zou de geannuleerde regels nog noemen.
        $linesCancelled = OrderLog::query()
            ->where('order_id', $order->id)
            ->where(fn ($query) => $query
                ->where('tag', self::LINES_CANCELLED_TAG)
                ->orWhere('note', 'like', '%zijn al geannuleerd bij Bol.com%'))
            ->exists();

        return $linesCancelled ? __('Een of meer regels zijn bij Bol geannuleerd.') : null;
    }

    /** Waarom deze bestelling geen factuurmail krijgt, of null. */
    public static function mailSkipReason(Order $order): ?string
    {
        if (! $order->bol_order_id) {
            return __('Geen Bol-bestelling.');
        }

        if ($reason = self::cancelledReason($order)) {
            return $reason;
        }

        if (! in_array($order->fulfillment_status, Bol::SHIPMENT_SYNC_STATUSES, true)) {
            return __('De bestelling is nog niet verzonden.');
        }

        if (in_array($order->retour_status, ['returned', 'partially_returned'], true)
            || $order->creditOrders()->exists()
            || $order->orderReturns()->where('status', '!=', OrderReturn::STATUS_REJECTED)->exists()) {
            return __('De bestelling is geretourneerd of gecrediteerd.');
        }

        if (! filter_var($order->email, FILTER_VALIDATE_EMAIL)) {
            return __('De bestelling heeft geen e-mailadres.');
        }

        return null;
    }
}
