<?php

namespace Dashed\DashedEcommerceBol\Models;

use Illuminate\Database\Eloquent\Model;
use Dashed\DashedEcommerceCore\Models\Order;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * De factuurmail van één Bol-bestelling. De rij is meteen de claim: bestaat
 * hij, dan gaat er geen tweede mail. Alleen STATUS_RETRY (de mail is nog niet
 * aan de mailserver aangeboden) wordt opnieuw opgepakt.
 */
class BolInvoiceMailLog extends Model
{
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_SENT = 'sent';
    public const STATUS_RETRY = 'retry';
    public const STATUS_FAILED = 'failed';

    protected $table = 'dashed__bol_invoice_mails';

    protected $guarded = [];

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'claimed_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
