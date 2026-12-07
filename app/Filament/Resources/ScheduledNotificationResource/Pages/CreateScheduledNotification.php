<?php

namespace App\Filament\Resources\ScheduledNotificationResource\Pages;

use App\Filament\Resources\ScheduledNotificationResource;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateScheduledNotification extends CreateRecord
{
    use HasWizard;
    use ValidatesReferences;

    protected static string $resource = ScheduledNotificationResource::class;

    protected function getSteps(): array
    {
        return ScheduledNotificationResource::wizardSteps();
    }

    protected function handleRecordCreation(array $data): Model
    {
        $this->assertOwnedReferences($data);

        $model = new (static::getModel());
        $model->fill($data);
        $model->user_id = Auth::id(); // not mass-assignable
        $model->save();

        return $model;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
