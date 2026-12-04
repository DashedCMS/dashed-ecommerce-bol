<?php

namespace Dashed\DashedEcommerceBol\Classes;

use Carbon\Carbon;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Models\Customsetting;

/** De instellingen per site van de factuurmail en de factuurupload. Alles staat standaard uit. */
class BolInvoiceSettings
{
    public const MAIL_ENABLED = 'bol_invoice_mail_enabled';
    public const MAIL_ENABLED_AT = 'bol_invoice_mail_enabled_at';
    public const MAIL_DAYS = 'bol_invoice_mail_days';
    public const MAIL_REVIEW_ENABLED = 'bol_invoice_mail_review_enabled';
    public const UPLOAD_ENABLED = 'bol_invoice_upload_enabled';

    public const DEFAULT_DAYS = 3;

    public static function mailEnabled(?string $siteId): bool
    {
        return (bool) Customsetting::get(self::MAIL_ENABLED, $siteId, 0);
    }

    /**
     * Aanzetten legt het startmoment vast: zendingen van daarvoor krijgen
     * nooit een mail. Opnieuw aanzetten na een pauze verschuift het.
     */
    public static function setMailEnabled(string $siteId, bool $enabled): void
    {
        $was = self::mailEnabled($siteId);

        Customsetting::set(self::MAIL_ENABLED, $enabled ? 1 : 0, $siteId);

        if ($enabled && (! $was || ! self::enabledAt($siteId))) {
            self::startNow($siteId);
        }
    }

    public static function startNow(string $siteId): void
    {
        Customsetting::set(self::MAIL_ENABLED_AT, now()->toIso8601String(), $siteId);
    }

    public static function enabledAt(?string $siteId): ?Carbon
    {
        $value = Customsetting::get(self::MAIL_ENABLED_AT, $siteId);

        return $value ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    public static function days(?string $siteId): int
    {
        $value = Customsetting::get(self::MAIL_DAYS, $siteId);

        return is_numeric($value) ? max(0, (int) $value) : self::DEFAULT_DAYS;
    }

    public static function reviewEnabled(?string $siteId): bool
    {
        return (bool) Customsetting::get(self::MAIL_REVIEW_ENABLED, $siteId, 1);
    }

    public static function uploadEnabled(?string $siteId): bool
    {
        return (bool) Customsetting::get(self::UPLOAD_ENABLED, $siteId, 0);
    }

    /** Voor de planning: staat de mail op minstens één site aan? */
    public static function anyMailEnabled(): bool
    {
        return rescue(fn () => collect(Sites::getSites())->contains(fn ($site) => self::mailEnabled($site['id'])), false, false);
    }

    public static function anyUploadEnabled(): bool
    {
        return rescue(fn () => collect(Sites::getSites())->contains(fn ($site) => self::uploadEnabled($site['id'])), false, false);
    }
}
