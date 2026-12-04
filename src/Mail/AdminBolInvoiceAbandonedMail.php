<?php

namespace Dashed\DashedEcommerceBol\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedCore\Notifications\DTOs\TelegramSummary;
use Dashed\DashedEcommerceBol\Models\BolInvoiceUpload;
use Dashed\DashedCore\Notifications\Contracts\SendsToTelegram;

/** Beheerdersmelding: een factuur voor een Bol-klant is niet gelukt en wordt niet meer geprobeerd. */
class AdminBolInvoiceAbandonedMail extends Mailable implements SendsToTelegram
{
    use Queueable;
    use SerializesModels;

    public const MAIL = 'mail';
    public const UPLOAD = 'upload';

    public function __construct(public string $kind, public ?Order $order, public string $reason, public ?BolInvoiceUpload $upload = null)
    {
    }

    public function build()
    {
        $siteId = ($this->upload?->site_id ?: $this->order?->site_id) ?: null;

        return $this
            ->from(Customsetting::get('site_from_email', $siteId), Customsetting::get('site_name', $siteId))
            ->subject($this->title())
            ->html($this->htmlBody());
    }

    public function telegramSummary(): TelegramSummary
    {
        return new TelegramSummary(
            title: $this->title(),
            fields: [__('Fout') => $this->reason],
            adminUrl: $this->orderUrl(),
        );
    }

    private function title(): string
    {
        $id = (string) ($this->order?->bol_order_id ?: $this->upload?->bol_order_id ?: '?');

        return $this->kind === self::UPLOAD
            ? __('Factuur voor Bol-bestelling :id niet geüpload', ['id' => $id])
            : __('Factuurmail voor Bol-bestelling :id niet verstuurd', ['id' => $id]);
    }

    private function orderUrl(): ?string
    {
        if (! $this->order) {
            return null;
        }

        return rescue(fn () => route('filament.dashed.resources.orders.view', ['record' => $this->order->id]), null, false);
    }

    private function htmlBody(): string
    {
        $html = '<p>' . e($this->title()) . '.</p>';
        $html .= '<p><strong>' . e(__('Laatste fout')) . ':</strong> ' . e($this->reason) . '</p>';

        if ($this->upload) {
            $html .= '<p>' . e(__('Zending :zending. Controleer eerst bij Bol of de factuur er al staat, want een upload is niet terug te draaien. Staat hij er niet, probeer dan opnieuw met: php artisan bol:upload-invoices --retry=:zending', ['zending' => $this->upload->shipment_id])) . '</p>';
        }

        if ($url = $this->orderUrl()) {
            $html .= '<p><a href="' . e($url) . '">' . e(__('Open de bestelling in het CMS')) . '</a></p>';
        }

        return $html;
    }
}
