<?php

namespace App\Filament\Resources\DatabaseConnectionResource\Pages;

use App\Filament\Resources\DatabaseConnectionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateDatabaseConnection extends CreateRecord
{
    protected static string $resource = DatabaseConnectionResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $model = new (static::getModel());
        $model->fill($data);
        $model->user_id = Auth::id(); // not mass-assignable

        $model->save();

        return $model;
    }
}
