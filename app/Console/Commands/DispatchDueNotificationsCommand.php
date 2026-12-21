<?php

namespace App\Console\Commands;

use App\Jobs\RunScheduledNotificationJob;
use App\Models\ScheduledNotification;
use App\Services\Notifications\NotificationHealth;
use App\Services\Notifications\ScheduleBuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Queues a run for every active scheduled notification whose time has come.
 * Runs every minute from the scheduler (routes/console.php).
 */
#[Signature('notifications:dispatch-due')]
#[Description('Queue the scheduled notifications that are due')]
class DispatchDueNotificationsCommand extends Command
{
    public function handle(ScheduleBuilder $schedules): int
    {
        // Lets the panel and notifications:diagnose tell whether the scheduler is running.
        NotificationHealth::recordSchedulerHeartbeat();

        $due = ScheduledNotification::query()
            ->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', now())
            ->get(['id', 'next_run_at', 'cron_expression', 'timezone']);

        $queued = 0;

        foreach ($due as $notification) {
            try {
                $next = $schedules->nextRunAt($notification->cron_expression, $notification->timezone);
            } catch (Throwable $e) {
                $this->error("Notification {$notification->id}: invalid schedule ({$e->getMessage()}).");

                continue;
            }

            // Claim the run: if another scheduler process got here first, the row has moved on.
            // Missed runs (e.g. while the server was down) are not caught up: one run, then the next scheduled time.
            $claimed = ScheduledNotification::whereKey($notification->id)
                ->where('next_run_at', $notification->next_run_at)
                ->update(['next_run_at' => $next]);

            if ($claimed === 1) {
                RunScheduledNotificationJob::dispatch($notification->id, 'schedule', $notification->next_run_at->toIso8601String());
                $queued++;
            }
        }

        $this->info("Queued {$queued} notification run(s).");

        return self::SUCCESS;
    }
}
