<?php

namespace App\Filament\Resources\SmtpConfigurationResource\Pages;

use Filament\Actions\DeleteAction;
use App\Filament\Resources\SmtpConfigurationResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditSmtpConfiguration extends EditRecord
{
    protected static string $resource = SmtpConfigurationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
