<?php

namespace App\Filament\Resources\EmailTrackingEventResource\Pages;

use App\Filament\Resources\EmailTrackingEventResource;
use Filament\Resources\Pages\ListRecords;

class ListEmailTrackingEvents extends ListRecords
{
    protected static string $resource = EmailTrackingEventResource::class;

    // Tracking events are recorded by the system, so there is no create action.
}
