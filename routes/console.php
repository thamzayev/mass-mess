<?php

use App\Models\ScheduledNotificationRun;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduled notifications: needs `php artisan schedule:work` (or a cron entry
// running `php artisan schedule:run` every minute) and a queue worker.
Schedule::command('notifications:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping();

// Delete old notification runs and their e-mails (massmess.scheduled_notifications.retention_days).
Schedule::command('model:prune', ['--model' => [ScheduledNotificationRun::class]])
    ->daily();
