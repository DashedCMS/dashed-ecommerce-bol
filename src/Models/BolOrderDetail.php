<?php

namespace Dashed\DashedEcommerceBol\Models;

use Illuminate\Database\Eloquent\Model;
use Dashed\DashedEcommerceCore\Models\Order;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * De factuurgegevens zoals Bol ze bij de bestelling gaf. Bewust niet op de
 * order zelf: een btw-nummer daar telt de order in het btw-overzicht als
 * verlegd, terwijl de klant bij Bol gewoon btw heeft betaald.
 */
class BolOrderDetail extends Model
{
    /** Zo vervangt Bol de velden nadat een klant om anonimisering vroeg. */
    public const ANONYMISED = 'ANONYMISED';

    protected $table = 'dashed__bol_order_details';

    protected $guarded = [];

    protected $casts = [
        'billing' => 'array',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * Bewaart `billingDetails` uit het orderantwoord van Bol. Zonder bruikbare
     * gegevens gebeurt er niets, zodat een latere lege of geanonimiseerde
     * respons niet over bewaarde gegevens heen schrijft.
     *
     * @param  array<string, mixed>  $bolOrder
     */
    public static function storeFromBol(Order $order, array $bolOrder): ?self
    {
        $billing = array_filter(
            (array) ($bolOrder['billingDetails'] ?? []),
            fn ($value) => filled($value) && $value !== self::ANONYMISED,
        );

        if ($billing === []) {
            return null;
        }

        return self::updateOrCreate(['order_id' => $order->id], [
            'billing' => $billing,
            'company' => $billing['company'] ?? null,
            'vat_number' => $billing['vatNumber'] ?? null,
            'kvk_number' => $billing['kvkNumber'] ?? null,
            'order_reference' => $billing['orderReference'] ?? null,
        ]);
    }
}
