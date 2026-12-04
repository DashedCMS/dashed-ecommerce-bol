<?php

namespace Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource;

class ListBolMailTexts extends ListRecords
{
    protected static string $resource = BolMailTextResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
