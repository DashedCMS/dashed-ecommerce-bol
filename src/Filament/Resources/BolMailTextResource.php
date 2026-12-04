<?php

namespace Dashed\DashedEcommerceBol\Filament\Resources;

use Closure;
use UnitEnum;
use BackedEnum;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Dashed\DashedCore\Classes\Sites;
use Dashed\DashedCore\Classes\Locales;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Dashed\DashedEcommerceBol\Models\BolMailText;
use Dashed\DashedEcommerceBol\Classes\BolMailTexts;
use Dashed\DashedEcommerceCore\Models\ProductGroup;
use Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource\Pages\EditBolMailText;
use Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource\Pages\ListBolMailTexts;
use Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource\Pages\CreateBolMailText;

/** Eigen teksten voor de factuurmail aan Bol-klanten. */
class BolMailTextResource extends Resource
{
    use \Dashed\DashedCore\Filament\Concerns\TranslatesResourceLabels;

    protected static ?string $model = BolMailText::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-envelope';
    protected static string | UnitEnum | null $navigationGroup = 'E-commerce';
    protected static ?string $navigationLabel = 'Bol mailteksten';
    protected static ?string $label = 'Bol mailtekst';
    protected static ?string $pluralLabel = 'Bol mailteksten';
    protected static ?int $navigationSort = 1010;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Select::make('site_id')
                    ->label(__('Site'))
                    ->options(fn () => collect(Sites::getSites())->pluck('name', 'id')->all())
                    ->default(fn () => Sites::getActive())
                    ->required(),
                Select::make('locale')
                    ->label(__('Taal'))
                    ->options(fn () => collect(Locales::getLocales())->mapWithKeys(fn ($locale) => [$locale['id'] => $locale['name'] ?? $locale['id']])->all())
                    ->default(fn () => Locales::getFirstLocale()['id'])
                    ->live()
                    ->required()
                    ->rules([fn (Get $get, ?BolMailText $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                        $exists = BolMailText::query()
                            ->where('site_id', $get('site_id'))
                            ->where('locale', $value)
                            ->where('product_group_id', $get('product_group_id') ?: null)
                            ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                            ->exists();

                        if ($exists) {
                            $fail(__('Voor deze site, taal en productgroep bestaat al een tekst.'));
                        }
                    }]),
                Select::make('product_group_id')
                    ->label(__('Productgroep'))
                    ->helperText(__('Leeg laten voor de tekst van de hele site.'))
                    ->options(fn () => ProductGroup::query()->get()->mapWithKeys(fn (ProductGroup $group) => [$group->id => $group->name ?: '#' . $group->id])->all())
                    ->searchable()
                    ->nullable(),
                TextInput::make('subject')
                    ->label(__('Onderwerp'))
                    ->maxLength(150)
                    ->placeholder(fn (Get $get) => BolMailTexts::defaults((string) ($get('locale') ?: 'nl'))['subject'])
                    ->helperText(__('Leeg is de standaardtekst. Plaatshouders: :namen', ['namen' => implode(' ', BolMailTexts::PLACEHOLDERS)]))
                    ->rules([self::textRule('subject')])
                    ->columnSpanFull(),
                Textarea::make('body')
                    ->label(__('Tekst van de mail'))
                    ->rows(8)
                    ->maxLength(2000)
                    ->placeholder(fn (Get $get) => BolMailTexts::defaults((string) ($get('locale') ?: 'nl'))['body'])
                    ->helperText(__('Geen links of domeinnamen en niets over korting, beloning of sterren.'))
                    ->rules([self::textRule('body')])
                    ->columnSpanFull(),
                Textarea::make('review_text')
                    ->label(__('Vraag om een beoordeling'))
                    ->rows(4)
                    ->maxLength(1000)
                    ->placeholder(fn (Get $get) => BolMailTexts::defaults((string) ($get('locale') ?: 'nl'))['review_text'])
                    ->helperText(__('In het Nederlands moet het woord "eerlijke" erin staan.'))
                    ->rules([self::textRule('review_text')])
                    ->columnSpanFull(),
            ]);
    }

    private static function textRule(string $field): Closure
    {
        return fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get, $field): void {
            if ($problem = BolMailTexts::problem((string) $value, (string) $get('locale'), $field)) {
                $fail($problem);
            }
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('site_id')
                    ->label(__('Site'))
                    ->sortable(),
                TextColumn::make('locale')
                    ->label(__('Taal'))
                    ->sortable(),
                TextColumn::make('productGroup.name')
                    ->label(__('Productgroep'))
                    ->placeholder(__('Hele site')),
                TextColumn::make('subject')
                    ->label(__('Onderwerp'))
                    ->placeholder(__('Standaardtekst'))
                    ->limit(60),
            ])
            ->recordActions([
                EditAction::make()->button(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBolMailTexts::route('/'),
            'create' => CreateBolMailText::route('/create'),
            'edit' => EditBolMailText::route('/{record}/edit'),
        ];
    }
}
