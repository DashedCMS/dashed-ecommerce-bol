<?php

namespace Dashed\DashedEcommerceBol\Commands;

use Illuminate\Console\Command;
use Dashed\DashedEcommerceBol\Classes\Bol;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceBol\Models\BolOrderDetail;

/**
 * Eenmalig na het uitrollen: haalt de factuurgegevens op van recente
 * Bol-orders. Bol geeft ze maar ongeveer een maand, ouder heeft geen zin.
 */
class BackfillBolOrderDetailsCommand extends Command
{
    protected $signature = 'bol:backfill-order-details
        {--days=31 : Hoe ver terug te kijken}
        {--dry-run : Niets opslaan, alleen tellen}';

    protected $description = 'Store Bol billing details for recent orders';

    public function handle(): int
    {
        $orders = Order::query()
            ->whereNotNull('bol_order_id')
            ->whereNull('credit_for_order_id')
            ->where('created_at', '>=', now()->subDays((int) $this->option('days')))
            ->whereNotIn('id', BolOrderDetail::query()->select('order_id'))
            ->orderByDesc('id')
            ->get();

        $found = 0;
        $missed = 0;

        foreach ($orders as $order) {
            $response = Bol::fetchOrder($order);

            if ($response === null || empty($response['billingDetails'])) {
                $missed++;
            } elseif ($this->option('dry-run') || BolOrderDetail::storeFromBol($order, $response)) {
                $found++;
            } else {
                $missed++;
            }

            usleep(Bol::REQUEST_THROTTLE_MICROSECONDS);
        }

        $this->info(($this->option('dry-run') ? 'Zou bewaren: ' : 'Bewaard: ') . $found . ', zonder gegevens: ' . $missed . ', van ' . $orders->count() . ' orders.');

        return self::SUCCESS;
    }
}
