<?php

namespace Dashed\DashedEcommerceBol;

use Spatie\LaravelPackageTools\Package;
use Illuminate\Console\Scheduling\Schedule;
use Dashed\DashedTranslations\Models\Translation;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Dashed\DashedEcommerceBol\Commands\RefreshBolToken;
use Dashed\DashedEcommerceBol\Commands\SyncShipmentsToBol;
use Dashed\DashedEcommerceBol\Commands\SyncBolReturnsCommand;
use Dashed\DashedEcommerceBol\Commands\SyncDeliveryDatesCommand;
use Dashed\DashedEcommerceBol\Commands\SyncOrdersFromBolCommand;
use Dashed\DashedEcommerceBol\Filament\Pages\Settings\BolSettingsPage;
use Dashed\DashedEcommerceBol\Commands\PruneBolShipmentErrorLogsCommand;

class DashedEcommerceBolServiceProvider extends PackageServiceProvider
{
    public static string $name = 'dashed-ecommerce-bol';

    public function bootingPackage()
    {
        \Dashed\DashedEcommerceCore\Classes\OrderOrigins::register('Bol', 'Bol.com', true);

        // Een klant die via Bol kocht mag geen nieuwsbrief krijgen: die is
        // klant van Bol en heeft ons geen toestemming gegeven. Achter een
        // guard, want een webshop zonder nieuwsbriefmodule heeft hier niets
        // aan. De bewaking kijkt naar het adres zelf, niet alleen naar de
        // herkomst van de bestelling: zie ExcludeBolCustomers.
        if (app()->bound('newsletter') && class_exists(\Dashed\DashedNewsletter\Exceptions\SuppressedEmailException::class)) {
            \Dashed\DashedEcommerceBol\Newsletter\ExcludeBolCustomers::register();
        }

        // Bol verbiedt verzendupdates en losse track & trace aan zijn klanten.
        \Dashed\DashedEcommerceBol\Classes\BolShippingMailGuard::register();

        // Uitkomst van een Bol-retour terugmelden aan Bol. Achter class_exists:
        // de events en het uitbreidingspunt bestaan pas sinds ec-core met
        // deelproject 3 van de retouren-epic.
        foreach ([
            \Dashed\DashedEcommerceCore\Events\Orders\OrderReturnProcessedEvent::class,
            \Dashed\DashedEcommerceCore\Events\Orders\OrderReturnClosedEvent::class,
            \Dashed\DashedEcommerceCore\Events\Orders\OrderReturnRejectedEvent::class,
        ] as $eventClass) {
            if (class_exists($eventClass)) {
                // Binnen rescue(), net als de nieuwsbriefluisteraar hierboven:
                // een wachtrij die de job niet aanneemt mag het verwerken,
                // sluiten of afkeuren van de retour zelf niet omgooien. Het
                // kwartiercommando zet de terugmelding daarna alsnog klaar.
                \Illuminate\Support\Facades\Event::listen($eventClass, function ($event): void {
                    if ($event->orderReturn->bol_return_id) {
                        rescue(function () use ($event): void {
                            // PendingDispatch stuurt de job pas weg bij het
                            // opruimen van het object; met unset() gebeurt dat
                            // binnen deze rescue in plaats van erna. De
                            // ShouldBeUnique-slot zit in PendingDispatch, dus
                            // dispatch() blijft de weg en niet Bus::dispatch().
                            $pending = \Dashed\DashedEcommerceBol\Jobs\HandleBolReturnJob::dispatch($event->orderReturn);
                            unset($pending);
                        });
                    }
                });
            }
        }

        // De verzending gaat pas naar Bol als de bestelling echt verzonden of
        // afgehandeld is én een track & trace heeft. Een label of T&T alleen
        // zet niets klaar: Bol zag de code anders dagen voor het pakket en
        // rekende die dagen als te laat geleverd (de strikes van Lovora). De
        // statuswissel en een later binnenkomende T&T zetten allebei dezelfde
        // unieke job klaar; de kwartierronde blijft het vangnet. Binnen
        // rescue(): een wachtrij die de job niet aanneemt mag de statuswissel
        // zelf niet omgooien.
        $queueShipmentSync = function (?\Dashed\DashedEcommerceCore\Models\Order $order): void {
            if ($order && \Dashed\DashedEcommerceBol\Classes\Bol::shouldSyncShipment($order)) {
                rescue(function () use ($order): void {
                    $pending = \Dashed\DashedEcommerceBol\Jobs\SyncBolShipmentJob::dispatch($order);
                    unset($pending);
                });
            }
        };

        if (class_exists(\Dashed\DashedEcommerceCore\Events\Orders\OrderFulfillmentStatusChangedEvent::class)) {
            \Illuminate\Support\Facades\Event::listen(
                \Dashed\DashedEcommerceCore\Events\Orders\OrderFulfillmentStatusChangedEvent::class,
                function ($event) use ($queueShipmentSync): void {
                    if (in_array($event->newStatus, \Dashed\DashedEcommerceBol\Classes\Bol::SHIPMENT_SYNC_STATUSES, true)) {
                        $queueShipmentSync($event->order);
                    }
                },
            );
        }

        \Illuminate\Support\Facades\Event::listen(
            'eloquent.created: ' . \Dashed\DashedEcommerceCore\Models\OrderTrackAndTrace::class,
            fn (\Dashed\DashedEcommerceCore\Models\OrderTrackAndTrace $trackAndTrace) => $queueShipmentSync($trackAndTrace->order),
        );

        // Levertijd op Bol als feedveld, zodat Channable die op het aanbod zet;
        // zie BolDeliveryCode. Via de haak van ec-core, die Bol niet kent.
        ecommerce()->builder('productFeedFields', [
            'bol_delivery_code' => fn (\Dashed\DashedEcommerceCore\Models\Product $product) => \Dashed\DashedEcommerceBol\Classes\BolDeliveryCode::forProduct($product),
        ]);

        if (class_exists(\Dashed\DashedEcommerceCore\Filament\Resources\OrderReturnResource\Actions\ReturnActionExtensions::class)) {
            foreach (['close', 'reject'] as $action) {
                \Dashed\DashedEcommerceCore\Filament\Resources\OrderReturnResource\Actions\ReturnActionExtensions::register(
                    $action,
                    fn (\Dashed\DashedEcommerceCore\Models\OrderReturn $record) => $record->bol_return_id ? [
                        \Filament\Forms\Components\Select::make('bol_handling_result')
                            ->label(__('Resultaat voor Bol'))
                            ->options(\Dashed\DashedEcommerceBol\Classes\BolHandlingResult::options())
                            ->default(\Dashed\DashedEcommerceBol\Classes\BolHandlingResult::NOT_MEETING_CONDITIONS)
                            ->required(),
                    ] : [],
                    function (\Dashed\DashedEcommerceCore\Models\OrderReturn $record, array $data): void {
                        if ($record->bol_return_id && ! empty($data['bol_handling_result'])) {
                            $record->forceFill(['bol_handling_result' => $data['bol_handling_result']])->save();
                        }
                    },
                );
            }
        }

        $this->app->booted(function () {
            $schedule = app(Schedule::class);
            // bol:refresh-token staat er bewust niet tussen: een token leeft vijf
            // minuten, en refreshToken() haalt er zelf een op wanneer dat nodig is.
            $schedule->command(SyncOrdersFromBolCommand::class)
                ->everyFiveMinutes()
                ->when(fn () => \Dashed\DashedEcommerceBol\Classes\Bol::hasCredentials())
                ->withoutOverlapping();
            $schedule->command(SyncShipmentsToBol::class)
                ->everyFifteenMinutes()
                ->when(fn () => \Dashed\DashedEcommerceBol\Classes\Bol::hasShipmentsToSync())
                ->withoutOverlapping();
            $schedule->command(SyncBolReturnsCommand::class)
                ->everyFifteenMinutes()
                ->withoutOverlapping();
            // Factuurmail en factuurupload staan standaard uit.
            $schedule->command(\Dashed\DashedEcommerceBol\Commands\SendBolInvoiceMailsCommand::class)
                ->hourly()
                ->when(fn () => \Dashed\DashedEcommerceBol\Classes\BolInvoiceSettings::anyMailEnabled())
                ->withoutOverlapping();
            $schedule->command(\Dashed\DashedEcommerceBol\Commands\UploadBolInvoicesCommand::class)
                ->everyFifteenMinutes()
                ->when(fn () => \Dashed\DashedEcommerceBol\Classes\BolInvoiceSettings::anyUploadEnabled())
                ->withoutOverlapping();
            // Vangnet: een Bol-adres dat toch op een nieuwsbrieflijst kwam
            // (een rechtstreekse query, een oudere versie) gaat er elke nacht af.
            if (app()->bound('newsletter')) {
                $schedule->command(\Dashed\DashedEcommerceBol\Commands\ExcludeBolCustomersFromNewsletter::class)
                    ->dailyAt('04:45')
                    ->withoutOverlapping();
            }
        });

        ecommerce()->builder('customOrderFields', [
            'bolOrderId' => [
                'label' => Translation::get('bol-order-number', 'bol-order-fields', 'Bol bestelnummer'),
                'hideFromCheckout' => true,
                'showOnInvoice' => true,
            ],
            'bolOrderCommission' => [
                'label' => Translation::get('bol-commission', 'bol-order-fields', 'Bol commissie'),
                'hideFromCheckout' => true,
                'showOnInvoice' => false,
            ],
        ]);

        if (method_exists(cms(), 'registerPersonalDataProvider')) {
            cms()->registerPersonalDataProvider(\Dashed\DashedEcommerceBol\PersonalData\BolPersonalDataProvider::class);
        }

        cms()->registerSettingsDocs(
            page: \Dashed\DashedEcommerceBol\Filament\Pages\Settings\BolSettingsPage::class,
            title: 'Bol instellingen',
            intro: 'Koppel de webshop met je bol partner account. Met de juiste sleutels kan de webshop bestellingen ophalen, voorraad bijwerken en producten beheren via bol. Per site stel je hier de inloggegevens van bol in.',
            sections: [
                [
                    'heading' => 'Wat kun je hier instellen?',
                    'body' => <<<MARKDOWN
Op deze pagina vul je twee gegevens in waarmee de webshop met bol mag praten:

1. De client ID van je bol partner account.
2. De bijbehorende client secret.

Beide gegevens haal je op bij bol zelf via het developer portaal. Zonder deze sleutels werkt de bol koppeling niet.
MARKDOWN,
                ],
                [
                    'heading' => 'Hoe zet je dit op?',
                    'body' => <<<MARKDOWN
1. Ga naar [developer.bol.com](https://developer.bol.com) en log in met je bol partner account.
2. Maak (of open) een set API credentials voor de webshop.
3. Kopieer de client ID en de client secret.
4. Plak deze in de velden hieronder.
5. Sla de instellingen op.
6. Controleer in het bol overzicht of bestellingen en voorraad netjes worden uitgewisseld.
MARKDOWN,
                ],
                [
                    'heading' => 'Factuur voor Bol-klanten',
                    'body' => <<<MARKDOWN
Twee schakelaars, allebei standaard uit:

1. **Factuurmail**: Bol-klanten krijgen een aantal dagen na verzending een eigen mail met de factuur, eventueel met de vraag om een eerlijke beoordeling op bol. Alleen voor zendingen van na het aanzetten.
2. **Factuur uploaden**: vraagt een klant bij bol om een factuur, dan wordt die geüpload. Een upload is niet terug te draaien.

De factuur voor bol heeft geen bankrekening, betaal-QR of website. Eigen teksten beheer je bij E-commerce, Bol mailteksten.
MARKDOWN,
                ],
            ],
            fields: [
                'Client ID' => 'De client ID uit je bol partner account. Dit is een soort gebruikersnaam waarmee de webshop zich bij bol meldt.',
                'Client secret' => 'De geheime sleutel die hoort bij de client ID. Deel deze waarde nooit met anderen en bewaar hem veilig.',
            ],
            tips: [
                'Maak in het developer portaal van bol een aparte set credentials per webshop. Zo kun je per site precies zien wat er gebeurt en eventueel een sleutel intrekken zonder andere shops te raken.',
                'Klopt er iets niet in de koppeling? Controleer dan eerst of je de client secret zonder spaties hebt geplakt. Een onzichtbare spatie is een veelvoorkomende oorzaak van foutmeldingen.',
                'Bewaar de client secret in een wachtwoordkluis. Bol toont de secret meestal maar een keer bij aanmaken, daarna kun je hem niet meer terugzien.',
            ],
        );

        // Knop "Bol-titel genereren" op de productgroep, via de haak van
        // ec-core zodat die dit pakket niet hoeft te kennen.
        ecommerce()->builder('productGroupHeaderActions', [
            'bol-title' => fn () => \Dashed\DashedEcommerceBol\Filament\Actions\GenerateBolTitleAction::make(),
        ]);

        // Bulkactie "Bol-titels genereren" op de productgroepenlijst: zet
        // GenerateBolTitlesJob klaar voor de selectie, op de achtergrond.
        ecommerce()->builder('productGroupBulkActions', [
            'bol-titles' => fn () => \Dashed\DashedEcommerceBol\Filament\Actions\GenerateBolTitlesBulkAction::make(),
        ]);
    }

    public function configurePackage(Package $package): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        cms()->registerSettingsPage(BolSettingsPage::class, 'Bol', 'archive-box', 'Koppel Bol');

        if (method_exists(cms(), 'registerIntegration')) {
            cms()->registerIntegration([
                'slug' => 'bol',
                'label' => 'Bol.com',
                'icon' => 'heroicon-o-shopping-bag',
                'category' => 'marketplace',
                'settings_page' => BolSettingsPage::class,
                'health_check' => fn (?string $siteId = null) => \Dashed\DashedCore\Integrations\IntegrationHealth::fromSettings(['bol_client_id', 'bol_client_secret'], $siteId, 'Client ID of secret ontbreekt'),
                'package' => 'dashed-ecommerce-bol',
            ]);
        }

        $package
            ->name('dashed-ecommerce-bol')
            ->hasTranslations()
            ->hasViews()
//            ->hasRoutes([
//                'bolRoutes',
//            ])
            ->hasCommands([
                SyncOrdersFromBolCommand::class,
                SyncDeliveryDatesCommand::class,
                \Dashed\DashedEcommerceBol\Commands\BackfillBolOrderDetailsCommand::class,
                RefreshBolToken::class,
                SyncShipmentsToBol::class,
                PruneBolShipmentErrorLogsCommand::class,
                SyncBolReturnsCommand::class,
                \Dashed\DashedEcommerceBol\Commands\ExcludeBolCustomersFromNewsletter::class,
                \Dashed\DashedEcommerceBol\Commands\SendBolInvoiceMailsCommand::class,
                \Dashed\DashedEcommerceBol\Commands\UploadBolInvoicesCommand::class,
                \Dashed\DashedEcommerceBol\Commands\PreviewBolInvoiceMailCommand::class,
            ]);

        cms()->builder('plugins', [
            new DashedEcommerceBolPlugin(),
        ]);
    }
}
