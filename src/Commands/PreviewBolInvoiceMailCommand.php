<?php

namespace Dashed\DashedEcommerceBol\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceBol\Mail\BolInvoiceMail;
use Dashed\DashedEcommerceBol\Classes\BolMailTexts;
use Dashed\DashedEcommerceBol\Classes\BolInvoicePdf;
use Dashed\DashedEcommerceBol\Newsletter\ExcludeBolCustomers;

/**
 * Stuurt de factuurmail van één bestelling naar een testadres. Markeert niets
 * en bewaart niets, de klant krijgt zijn mail gewoon nog.
 */
class PreviewBolInvoiceMailCommand extends Command
{
    protected $signature = 'bol:preview-invoice-mail
        {order : Order-id, Bol-ordernummer of factuurnummer}
        {email : Testadres, nooit dat van de klant}
        {--locale= : Teksten in een andere taal tonen}';

    protected $description = 'Send a preview of the Bol invoice mail to a test address';

    public function handle(): int
    {
        $order = $this->findOrder((string) $this->argument('order'));
        $email = trim((string) $this->argument('email'));

        if (! $order || ! $order->bol_order_id) {
            $this->error('Geen Bol-bestelling gevonden.');

            return self::FAILURE;
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)
            || ExcludeBolCustomers::isBolDomain($email)
            || strcasecmp($email, (string) $order->email) === 0) {
            $this->error('Geef een eigen testadres op, geen Bol-adres en niet dat van de klant.');

            return self::FAILURE;
        }

        if (! BolInvoicePdf::hasInvoiceNumber($order)) {
            $this->error('Deze bestelling heeft nog geen factuurnummer; een voorbeeld deelt er geen uit.');

            return self::FAILURE;
        }

        $locale = (string) $this->option('locale') ?: null;
        if ($locale) {
            $order->locale = $locale;
        }

        Mail::to($email)->send(new BolInvoiceMail($order, BolMailTexts::resolve($order), BolInvoicePdf::render($order), '[Voorbeeld] '));

        $this->info('Voorbeeld van ' . $order->invoice_id . ' verstuurd naar ' . $email . '.');

        return self::SUCCESS;
    }

    private function findOrder(string $reference): ?Order
    {
        return (ctype_digit($reference) ? Order::query()->find((int) $reference) : null)
            ?? Order::query()->where('bol_order_id', $reference)->whereNull('credit_for_order_id')->first()
            ?? Order::query()->where('invoice_id', $reference)->first();
    }
}
