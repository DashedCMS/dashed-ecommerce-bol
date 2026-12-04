<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Symfony\Component\Mime\Address;
use Illuminate\Support\Facades\Event;
use Illuminate\Mail\Events\MessageSending;
use Dashed\DashedEcommerceCore\Mail\TrackandTraceMail;
use Dashed\DashedEcommerceCore\Models\OrderTrackAndTrace;
use Dashed\DashedEcommerceBol\Newsletter\ExcludeBolCustomers;
use Dashed\DashedEcommerceCore\Mail\FulfillmentStatus\FulfillmentStatusChangedBaseMail;

/**
 * Bol verbiedt verzendupdates en losse track & trace aan zijn klanten, tenzij
 * de klant erom vraagt. Er wordt op het adres gekeken en niet op de herkomst:
 * ook een kassa- of vervangende order kan het doorstuuradres van Bol dragen.
 * Andere mail (antwoorden, facturen) gaat gewoon.
 */
class BolShippingMailGuard
{
    public static function register(): void
    {
        // Vooraf, zodat de order geen logregel "track & trace verstuurd" krijgt.
        Event::listen(
            'eloquent.creating: ' . OrderTrackAndTrace::class,
            function (OrderTrackAndTrace $trackAndTrace): void {
                if (ExcludeBolCustomers::isBolDomain($trackAndTrace->order?->email)) {
                    $trackAndTrace->mailCustomer = false;
                }
            },
        );

        // Het vangnet voor de statusmails en elke andere weg naar dezelfde mails.
        Event::listen(MessageSending::class, function (MessageSending $event) {
            if (self::blocks($event->data['__laravel_mailable'] ?? null, $event->message->getTo())) {
                return false;
            }
        });
    }

    /** @param  array<int, Address>  $recipients */
    public static function blocks(?string $mailable, array $recipients): bool
    {
        if (! $mailable
            || ! (is_a($mailable, TrackandTraceMail::class, true) || is_a($mailable, FulfillmentStatusChangedBaseMail::class, true))) {
            return false;
        }

        foreach ($recipients as $recipient) {
            if (ExcludeBolCustomers::isBolDomain($recipient->getAddress())) {
                return true;
            }
        }

        return false;
    }
}
