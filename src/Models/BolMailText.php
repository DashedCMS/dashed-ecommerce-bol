<?php

namespace Dashed\DashedEcommerceBol\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Dashed\DashedEcommerceCore\Models\ProductGroup;

/**
 * Eigen tekst voor de factuurmail aan Bol-klanten, per site en taal en
 * eventueel per productgroep. Een leeg veld valt terug op de laag eronder.
 */
class BolMailText extends Model
{
    protected $table = 'dashed__bol_mail_texts';

    protected $guarded = [];

    public function productGroup(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'product_group_id');
    }
}
