<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ScheduledNotificationResource;
use App\Models\Email;
use App\Models\ScheduledNotification;
use App\Models\ScheduledNotificationRun;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Headline numbers for the current user's scheduled notifications.
 */
class ScheduledNotificationStatsOverview extends BaseWidget
{
    protected static ?int $sort = 3;

    protected ?string $heading = 'Scheduled notifications';

    protected ?string $pollingInterval = '30s';

    /** E-mails pending longer than this suggest that no queue worker is running. */
    private const STUCK_AFTER_MINUTES = 15;

    protected function getStats(): array
    {
        $userId = Auth::id();
        $since = now()->subDays(30);
        $url = ScheduledNotificationResource::getUrl();

        $notifications = ScheduledNotification::where('user_id', $userId);
        $total = (clone $notifications)->count();
        $active = (clone $notifications)->where('is_active', true)->count();
        $failing = (clone $notifications)->where('last_status', ScheduledNotificationRun::STATUS_FAILED)->count();
        $nextRun = (clone $notifications)->where('is_active', true)->whereNotNull('next_run_at')->min('next_run_at');

        $runs = ScheduledNotificationRun::whereHas('scheduledNotification', fn ($q) => $q->where('user_id', $userId))
            ->where('created_at', '>=', $since);
        $runCount = (clone $runs)->count();
        $failedRuns = (clone $runs)->where('status', ScheduledNotificationRun::STATUS_FAILED)->count();
        $emptyRuns = (clone $runs)->where('status', ScheduledNotificationRun::STATUS_NO_DATA)->count();

        $emails = Email::where('user_id', $userId)->whereNotNull('scheduled_notification_run_id');
        $sent = (clone $emails)->where('status', 'sent')->where('sent_at', '>=', $since)->count();
        $failedEmails = (clone $emails)->where('status', 'failed')->where('updated_at', '>=', $since)->count();
        $pending = (clone $emails)->where('status', 'pending')->count();
        $stuck = $pending > 0 && (clone $emails)->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))->exists();

        return [
            Stat::make('Active notifications', "{$active} / {$total}")
                ->description($nextRun ? 'Next run '.Carbon::parse($nextRun)->diffForHumans() : 'Nothing scheduled')
                ->descriptionIcon('heroicon-m-clock')
                ->color('primary')
                ->url($url),
            Stat::make('Failing notifications', $failing)
                ->description($failing ? 'Last run failed: open the run for the error' : 'All last runs succeeded')
                ->descriptionIcon($failing ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-check-circle')
                ->color($failing ? 'danger' : 'success')
                ->url($url),
            Stat::make('Runs, last 30 days', $runCount)
                ->description("{$failedRuns} failed · {$emptyRuns} with nothing to send")
                ->descriptionIcon('heroicon-m-play')
                ->color($failedRuns ? 'warning' : 'gray'),
            Stat::make('E-mails sent, last 30 days', $sent)
                ->description("{$failedEmails} failed")
                ->descriptionIcon($failedEmails ? 'heroicon-m-exclamation-circle' : 'heroicon-m-paper-airplane')
                ->color($failedEmails ? 'warning' : 'success'),
            Stat::make('Waiting to send', $pending)
                ->description($stuck
                    ? 'Waiting over '.self::STUCK_AFTER_MINUTES.' min: is the queue worker running?'
                    : 'E-mails in the queue')
                ->descriptionIcon($stuck ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-inbox-stack')
                ->color($stuck ? 'danger' : 'gray'),
        ];
    }
}
