<?php

namespace Dashed\DashedEcommerceBol\Commands;

use Illuminate\Console\Command;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedEcommerceBol\Models\BolInvoiceUpload;
use Dashed\DashedEcommerceBol\Classes\BolInvoiceUploader;

class UploadBolInvoicesCommand extends Command
{
    protected $signature = 'bol:upload-invoices
        {--retry= : Zending-id om met de hand opnieuw te proberen, na controle bij Bol}';

    protected $description = 'Upload invoices to Bol for open invoice requests';

    public function handle(): int
    {
        if ($shipmentId = (string) $this->option('retry')) {
            return $this->retry($shipmentId);
        }

        foreach (Sites::getSites() as $site) {
            BolInvoiceUploader::run($site['id']);
        }

        return self::SUCCESS;
    }

    private function retry(string $shipmentId): int
    {
        $upload = BolInvoiceUpload::query()->where('shipment_id', $shipmentId)->first();

        if (! $upload) {
            $this->error("Geen factuurverzoek bekend voor zending '{$shipmentId}'.");

            return self::FAILURE;
        }

        if (! BolInvoiceUploader::retry($upload)) {
            $this->error("Zending {$shipmentId} staat op {$upload->status}; opnieuw proberen kan niet.");

            return self::FAILURE;
        }

        $upload->refresh();
        $this->info("Zending {$shipmentId} staat nu op {$upload->status}" . ($upload->error ? ': ' . $upload->error : '') . '.');

        return self::SUCCESS;
    }
}
