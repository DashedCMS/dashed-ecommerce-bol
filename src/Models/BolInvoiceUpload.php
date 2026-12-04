<?php

namespace Dashed\DashedEcommerceBol\Models;

use Illuminate\Database\Eloquent\Model;
use Dashed\DashedEcommerceCore\Models\Order;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Het factuurverzoek van een klant bij Bol, per zending. */
class BolInvoiceUpload extends Model
{
    /** Wacht op de (volgende) uploadpoging. */
    public const STATUS_PENDING = 'pending';
    public const STATUS_UPLOADING = 'uploading';
    /** Bol heeft het bestand aangenomen, de verwerking loopt nog. */
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_SUCCESS = 'success';
    /** Het verzoek staat niet meer open bij Bol; er is niets geüpload. */
    public const STATUS_WITHDRAWN = 'withdrawn';
    public const STATUS_ABANDONED = 'abandoned';
    /** Niet vast te stellen of Bol het bestand heeft: nooit vanzelf opnieuw. */
    public const STATUS_UNKNOWN = 'unknown';

    /** Alleen hierna mag een mens de upload opnieuw laten proberen. */
    public const RETRYABLE_BY_HAND = [self::STATUS_ABANDONED, self::STATUS_UNKNOWN, self::STATUS_WITHDRAWN];

    protected $table = 'dashed__bol_invoice_uploads';

    protected $guarded = [];

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'claimed_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
