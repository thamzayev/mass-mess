<?php

namespace App\Console\Commands;

use App\Models\ScheduledNotification;
use App\Services\Notifications\NotificationHealth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Explains why scheduled notifications do or do not run: scheduler, queue worker,
 * each notification's next run time, and recent job failures.
 */
#[Signature('notifications:diagnose')]
#[Description('Check the scheduler, the queue worker and the scheduled notifications')]
class DiagnoseNotificationsCommand extends Command
{
    public function handle(NotificationHealth $health): int
    {
        $now = now();
        $connection = config('queue.default');

        $this->components->twoColumnDetail('Server time ('.config('app.timezone').')', $now->format('Y-m-d H:i:s'));
        $this->components->twoColumnDetail('Queue connection', $connection.' ('.config("queue.connections.{$connection}.driver").')');
        $this->components->twoColumnDetail('Config cached', app()->configurationIsCached() ? 'yes (run "php artisan optimize" after changing .env)' : 'no');

        $lastSeen = $health->schedulerLastSeen();
        $this->components->twoColumnDetail('Scheduler last ran', $lastSeen ? $lastSeen->format('Y-m-d H:i:s').' ('.$lastSeen->diffForHumans().')' : 'never');

        if ($backlog = $health->queueBacklog()) {
            $this->components->twoColumnDetail('Jobs waiting in the queue', $backlog['pending']
                .($backlog['oldest'] ? ', oldest since '.$backlog['oldest']->format('Y-m-d H:i:s') : '')
                .", of which notification runs: {$backlog['scheduled_runs']}");
        }

        $failed = $health->failedJobs();
        if ($failed) {
            $this->components->twoColumnDetail('Failed jobs', (string) $failed['count']);
        }

        $this->newLine();
        $notifications = ScheduledNotification::orderBy('id')->get();

        if ($notifications->isEmpty()) {
            $this->components->info('There are no scheduled notifications.');
        } else {
            $this->table(
                ['ID', 'Name', 'Active', 'Cron', 'Timezone', 'Next run', 'Last run', 'Last status', 'Failures', 'Note'],
                $notifications->map(fn (ScheduledNotification $n) => [
                    $n->id,
                    mb_strimwidth($n->name, 0, 30, '...'),
                    $n->is_active ? 'yes' : 'no',
                    $n->cron_expression,
                    $n->timezone,
                    $n->next_run_at?->format('Y-m-d H:i') ?? '-',
                    $n->last_run_at?->format('Y-m-d H:i') ?? '-',
                    $n->last_status ?? '-',
                    $n->consecutive_failures,
                    match (true) {
                        ! $n->is_active => 'paused: activate it to run',
                        $n->next_run_at === null => 'no next run: save it again',
                        $n->next_run_at->lt($now->copy()->subMinutes(2)) => 'overdue: the scheduler is not picking it up',
                        default => '',
                    },
                ])->all(),
            );
        }

        if ($failed && $failed['latest'] !== []) {
            $this->newLine();
            $this->line('Latest failed jobs (details: php artisan queue:failed):');
            foreach ($failed['latest'] as $job) {
                $this->line("  {$job['failed_at']}  {$job['job']}: ".mb_strimwidth($job['error'], 0, 160, '...'));
            }
        }

        $this->newLine();
        $problems = $health->problems();

        if ($problems === []) {
            $this->components->info('No problems found with the scheduler or the queue worker.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        return self::FAILURE;
    }
}
