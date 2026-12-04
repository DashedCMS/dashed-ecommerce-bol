<?php

namespace Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Dashed\DashedEcommerceBol\Filament\Resources\BolMailTextResource;

class EditBolMailText extends EditRecord
{
    protected static string $resource = BolMailTextResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
