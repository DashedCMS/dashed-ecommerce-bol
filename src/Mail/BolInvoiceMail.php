<?php

namespace Dashed\DashedEcommerceBol\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\View;
use Illuminate\Mail\Mailables\Headers;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceBol\Classes\BolInvoicePdf;
use Dashed\DashedEcommerceBol\Classes\BolProductLinks;

/**
 * De mail aan een Bol-klant met de factuur. Bewust een eigen weergave en niet
 * de Dashed-mailtemplate: niets dat naar de eigen winkel wijst, alleen bij de
 * vraag om een beoordeling een link naar het artikel op bol.
 * Niet in de wachtrij, zodat de verzender weet of hij weg is.
 */
class BolInvoiceMail extends Mailable
{
    private const DEFAULT_COLOR = '#333333';

    private string $body;

    /** @param  array{subject: string, body: string, review_text: ?string, closing: string}  $texts */
    public function __construct(public Order $order, private array $texts, private string $pdf, private string $subjectPrefix = '')
    {
        // Hier al renderen: een fout in de weergave valt dan vóór het verzenden.
        $this->body = $this->renderBody();
    }

    /** Geen open- en kliktracking: die zet een pixel of link naar de eigen winkel in de mail. */
    public function headers(): Headers
    {
        return new Headers(text: [
            'X-PM-Track-Opens' => 'false',
            'X-PM-Track-Links' => 'None',
        ]);
    }

    public function build()
    {
        $siteId = $this->order->site_id ?: null;

        return $this
            ->from(Customsetting::get('site_from_email', $siteId), Customsetting::get('site_name', $siteId))
            ->subject($this->subjectPrefix . $this->texts['subject'])
            ->html($this->body)
            ->attachData($this->pdf, BolInvoicePdf::filename($this->order), ['mime' => 'application/pdf']);
    }

    private function renderBody(): string
    {
        $siteId = $this->order->site_id ?: null;
        $logo = Customsetting::get('mail_logo', $siteId) ?: Customsetting::get('site_logo', $siteId);
        $color = (string) Customsetting::get('mail_primary_color', $siteId);

        return View::make('dashed-ecommerce-bol::mail.invoice', [
            'locale' => $this->order->locale ?: 'nl',
            'siteName' => (string) Customsetting::get('site_name', $siteId),
            'logoUrl' => $logo ? rescue(fn () => mediaHelper()->getSingleMedia($logo, 'original')->url ?? null, null, false) : null,
            'color' => preg_match('/^#[0-9a-f]{3,8}$/i', $color) ? $color : self::DEFAULT_COLOR,
            'texts' => $this->texts,
            'links' => filled($this->texts['review_text'] ?? null) ? BolProductLinks::forOrder($this->order) : [],
        ])->render();
    }
}
