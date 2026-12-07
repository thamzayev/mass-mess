<?php

namespace App\Notifications;

use App\Filament\Resources\ScheduledNotificationResource;
use App\Models\ScheduledNotification;
use App\Models\ScheduledNotificationRun;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells the owner that a scheduled notification run failed (shown in the panel's notifications).
 */
class ScheduledNotificationFailed extends Notification
{
    use Queueable;

    public function __construct(
        private readonly ScheduledNotification $notification,
        private readonly ScheduledNotificationRun $run,
        private readonly string $errorMessage,
        private readonly bool $paused,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $body = 'Error: '.Str::limit($this->errorMessage, 200);
        if ($this->paused) {
            $body = 'It failed too many times in a row and was paused. '.$body;
        }

        return [
            'title' => "Scheduled notification \"{$this->notification->name}\" failed",
            'body' => $body,
            'scheduled_notification_id' => $this->notification->id,
            'scheduled_notification_run_id' => $this->run->id,
            'icon' => 'heroicon-o-x-circle',
            'iconColor' => 'danger',
            'format' => 'filament',
            'actions' => [
                [
                    'name' => 'view',
                    'label' => 'Open',
                    'url' => ScheduledNotificationResource::getUrl('edit', ['record' => $this->notification->id]),
                ],
            ],
        ];
    }
}
