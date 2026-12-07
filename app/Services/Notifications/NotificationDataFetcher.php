<?php

namespace App\Services\Notifications;

use App\Models\ScheduledNotification;
use App\Services\ExternalDatabase\ExternalDatabaseException;
use App\Services\ExternalDatabase\ExternalDatabaseManager;
use App\Services\ExternalDatabase\QueryResult;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Runs a notification's query, with values for the bind variables it may use:
 *
 *   :run_at       the time of this run
 *   :last_run_at  the time of the previous successful run; before the first one,
 *                 the previous scheduled time (so the first run covers one interval)
 *
 * Both are strings "YYYY-MM-DD HH24:MI:SS" in the notification's timezone, which
 * Oracle compares with DATE and TIMESTAMP columns directly.
 */
class NotificationDataFetcher
{
    public const BIND_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly ExternalDatabaseManager $databases,
        private readonly ScheduleBuilder $schedules,
    ) {}

    /**
     * @return array{0: QueryResult, 1: CarbonImmutable} the result and the window start (:last_run_at)
     *
     * @throws ExternalDatabaseException
     */
    public function fetch(ScheduledNotification $notification, CarbonInterface $runAt, int $maxRows): array
    {
        $connection = $notification->databaseConnection;

        if (! $connection || $connection->user_id !== $notification->user_id) {
            throw new ExternalDatabaseException('Choose one of your database connections.');
        }

        $windowStart = $this->windowStart($notification, $runAt);
        $timezone = $notification->timezone ?: config('app.timezone');

        $result = $this->databases->select($connection, (string) $notification->query, [
            'run_at' => CarbonImmutable::instance($runAt)->setTimezone($timezone)->format(self::BIND_FORMAT),
            'last_run_at' => $windowStart->setTimezone($timezone)->format(self::BIND_FORMAT),
        ], $maxRows);

        return [$result, $windowStart];
    }

    public function windowStart(ScheduledNotification $notification, CarbonInterface $runAt): CarbonImmutable
    {
        if ($notification->last_success_at) {
            return CarbonImmutable::instance($notification->last_success_at);
        }

        try {
            $schedule = $notification->schedule ?? [];
            $cron = $notification->cron_expression ?: $this->schedules->toCron($schedule);

            return $this->schedules->previousRunAt($cron, $notification->timezone ?: config('app.timezone'), $runAt);
        } catch (Throwable) {
            return CarbonImmutable::instance($runAt)->subDay();
        }
    }
}
