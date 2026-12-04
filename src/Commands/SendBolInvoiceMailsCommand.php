<?php

namespace Dashed\DashedEcommerceBol\Commands;

use Illuminate\Console\Command;
use Dashed\DashedEcommerceBol\Classes\BolInvoiceMailer;

class SendBolInvoiceMailsCommand extends Command
{
    protected $signature = 'bol:send-invoice-mails';

    protected $description = 'Send Bol customers their invoice mail after shipment';

    public function handle(): int
    {
        $result = BolInvoiceMailer::sendDue();

        $this->info('Verstuurd: ' . $result['sent'] . ', mislukt: ' . $result['failed'] . '.');

        return self::SUCCESS;
    }
}
