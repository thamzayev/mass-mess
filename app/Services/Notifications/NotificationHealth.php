<?php

namespace App\Services\Notifications;

use App\Models\ScheduledNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Tells whether the two background processes scheduled notifications depend on
 * are running: the scheduler (cron "schedule:run" or "schedule:work") and a queue
 * worker ("queue:work"). Without them notifications stay "scheduled" and never run.
 */
class NotificationHealth
{
    /** Written by notifications:dispatch-due each time the scheduler runs it. */
    public const HEARTBEAT_KEY = 'notifications:scheduler-heartbeat';

    /** The scheduler runs every minute; allow some delay before calling it stopped. */
    private const SCHEDULER_GRACE_MINUTES = 3;

    /** A job waiting this long means no worker is taking jobs. */
    private const QUEUE_GRACE_MINUTES = 3;

    public static function recordSchedulerHeartbeat(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->toIso8601String());
    }

    public function schedulerLastSeen(): ?CarbonImmutable
    {
        $value = Cache::get(self::HEARTBEAT_KEY);

        return $value ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    /**
     * Jobs waiting in the database queue (other drivers cannot be inspected here).
     *
     * @return array{pending: int, oldest: ?CarbonImmutable, scheduled_runs: int}|null
     */
    public function queueBacklog(): ?array
    {
        $connection = config('queue.default');

        if (config("queue.connections.{$connection}.driver") !== 'database') {
            return null;
        }

        $table = config("queue.connections.{$connection}.table", 'jobs');

        try {
            $waiting = DB::connection(config("queue.connections.{$connection}.connection"))
                ->table($table)
                ->whereNull('reserved_at')
                ->where('available_at', '<=', now()->getTimestamp());

            $oldest = (clone $waiting)->min('available_at');

            return [
                'pending' => (clone $waiting)->count(),
                'oldest' => $oldest ? CarbonImmutable::createFromTimestamp((int) $oldest, config('app.timezone')) : null,
                'scheduled_runs' => (clone $waiting)->where('payload', 'like', '%RunScheduledNotificationJob%')->count(),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{count: int, latest: list<array{failed_at: string, job: string, error: string}>}|null
     */
    public function failedJobs(int $latest = 5): ?array
    {
        try {
            if (! Schema::hasTable('failed_jobs')) {
                return null;
            }

            $rows = DB::table('failed_jobs')->latest('failed_at')->limit($latest)->get(['payload', 'exception', 'failed_at']);

            return [
                'count' => DB::table('failed_jobs')->count(),
                'latest' => $rows->map(fn ($row) => [
                    'failed_at' => (string) $row->failed_at,
                    'job' => (string) (json_decode($row->payload, true)['displayName'] ?? '?'),
                    'error' => strtok((string) $row->exception, "\n") ?: '',
                ])->all(),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Problems that stop notifications from running, in plain language.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $connection = config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");

        if ($driver === 'null') {
            $problems[] = 'QUEUE_CONNECTION is "null": queued work is thrown away, so nothing is ever run or sent. Set QUEUE_CONNECTION=database.';
        }

        $hasActive = ScheduledNotification::where('is_active', true)->exists();
        $lastSeen = $this->schedulerLastSeen();

        if ($hasActive && ($lastSeen === null || $lastSeen->lt(now()->subMinutes(self::SCHEDULER_GRACE_MINUTES)))) {
            $problems[] = ($lastSeen === null
                    ? 'The scheduler has never checked for due notifications.'
                    : 'The scheduler has not checked for due notifications since '.$lastSeen->format('Y-m-d H:i').'.')
                .' Add the cron entry "* * * * * cd '.base_path().' && php artisan schedule:run" (or keep "php artisan schedule:work" running).';
        }

        $backlog = $this->queueBacklog();

        if ($backlog && $backlog['oldest'] && $backlog['oldest']->lt(now()->subMinutes(self::QUEUE_GRACE_MINUTES))) {
            $problems[] = "No queue worker is taking jobs: {$backlog['pending']} job(s) waiting since "
                .$backlog['oldest']->format('Y-m-d H:i').'. Start "php artisan queue:work" (under Supervisor, systemd or NSSM).';
        }

        return $problems;
    }
}
