<?php

namespace App\Filament\Resources\ScheduledNotificationResource\Pages;

use App\Filament\Resources\ScheduledNotificationResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditScheduledNotification extends EditRecord
{
    use ValidatesReferences;

    protected static string $resource = ScheduledNotificationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ScheduledNotificationResource::runNowAction(),
            ScheduledNotificationResource::toggleActiveAction()
                ->after(fn () => $this->refreshFormData(['is_active'])),
            DeleteAction::make(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->assertOwnedReferences($data);

        if (! empty($data['is_active']) && ! $record->is_active) {
            $record->consecutive_failures = 0;
        }

        $record->update($data);

        return $record;
    }
}
