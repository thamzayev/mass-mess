<?php

namespace App\Filament\Resources\DatabaseConnectionResource\Pages;

use App\Filament\Resources\DatabaseConnectionResource;
use App\Models\DatabaseConnection;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDatabaseConnection extends EditRecord
{
    protected static string $resource = DatabaseConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')
                ->label('Test saved connection')
                ->icon('heroicon-o-bolt')
                ->color('gray')
                ->action(fn (DatabaseConnection $record) => DatabaseConnectionResource::runTest($record, persist: true)),
            DeleteAction::make(),
        ];
    }
}
