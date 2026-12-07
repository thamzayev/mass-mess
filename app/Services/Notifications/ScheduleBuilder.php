<?php

namespace App\Services\Notifications;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Cron\CronExpression;
use InvalidArgumentException;

/**
 * Turns the schedule chosen in the form into a cron expression and computes run times.
 *
 * Schedule array keys (all optional except frequency):
 *  - frequency: minutes | hourly | daily | weekly | monthly | cron
 *  - every_minutes (minutes), every_hours + at_minute (hourly)
 *  - time "HH:MM" (daily, weekly, monthly), days [0-6, 0 = Sunday] (weekly), day_of_month 1-28|L (monthly)
 *  - from_hour / until_hour (0-24, until exclusive) and weekdays_only (minutes, hourly; weekdays_only also daily)
 *  - expression (cron)
 */
class ScheduleBuilder
{
    public const FREQUENCIES = [
        'minutes' => 'Every few minutes',
        'hourly' => 'Hourly',
        'daily' => 'Daily',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'cron' => 'Custom (cron expression)',
    ];

    public const MINUTE_INTERVALS = [1, 2, 5, 10, 15, 20, 30];

    public const HOUR_INTERVALS = [1, 2, 3, 4, 6, 8, 12];

    public const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];

    /**
     * @throws InvalidArgumentException
     */
    public function toCron(array $schedule): string
    {
        $frequency = $schedule['frequency'] ?? 'daily';
        $dow = ! empty($schedule['weekdays_only']) ? '1-5' : '*';

        $cron = match ($frequency) {
            'minutes' => $this->minutesCron($schedule, $dow),
            'hourly' => $this->hourlyCron($schedule, $dow),
            'daily' => $this->atTime($schedule).' * * '.$dow,
            'weekly' => $this->atTime($schedule).' * * '.$this->days($schedule),
            'monthly' => $this->atTime($schedule).' '.$this->dayOfMonth($schedule).' * *',
            'cron' => trim(preg_replace('/\s+/', ' ', (string) ($schedule['expression'] ?? ''))),
            default => throw new InvalidArgumentException("Unknown frequency \"{$frequency}\"."),
        };

        if (! CronExpression::isValidExpression($cron)) {
            throw new InvalidArgumentException("\"{$cron}\" is not a valid cron expression.");
        }

        return $cron;
    }

    public function isValid(array $schedule): bool
    {
        try {
            $this->toCron($schedule);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The next run strictly after $from, in the application timezone.
     */
    public function nextRunAt(string $cron, string $timezone, ?CarbonInterface $from = null): CarbonImmutable
    {
        return $this->nextRunDates($cron, $timezone, 1, $from)[0];
    }

    /**
     * @return list<CarbonImmutable> in the application timezone
     */
    public function nextRunDates(string $cron, string $timezone, int $count, ?CarbonInterface $from = null): array
    {
        $expression = new CronExpression($cron);
        $from = CarbonImmutable::instance($from ?? now())->setTimezone($timezone);
        $dates = [];

        for ($i = 0; $i < $count; $i++) {
            $dates[] = CarbonImmutable::instance($expression->getNextRunDate($from, $i, false, $timezone))
                ->setTimezone(config('app.timezone'));
        }

        return $dates;
    }

    /**
     * The scheduled time before $from, in the application timezone.
     */
    public function previousRunAt(string $cron, string $timezone, ?CarbonInterface $from = null): CarbonImmutable
    {
        $from = CarbonImmutable::instance($from ?? now())->setTimezone($timezone);

        return CarbonImmutable::instance((new CronExpression($cron))->getPreviousRunDate($from, 0, false, $timezone))
            ->setTimezone(config('app.timezone'));
    }

    /**
     * A short description, e.g. "Every 15 minutes, 08:00-18:00, Mon-Fri".
     */
    public function describe(array $schedule): string
    {
        $frequency = $schedule['frequency'] ?? 'daily';
        $time = $this->timeLabel($schedule);
        $hours = $this->hoursLabel($schedule);
        $weekdays = ! empty($schedule['weekdays_only']) ? ', Mon-Fri' : '';

        return match ($frequency) {
            'minutes' => ((int) ($schedule['every_minutes'] ?? 15) === 1 ? 'Every minute' : 'Every '.(int) ($schedule['every_minutes'] ?? 15).' minutes').$hours.$weekdays,
            'hourly' => ((int) ($schedule['every_hours'] ?? 1) === 1 ? 'Hourly' : 'Every '.(int) $schedule['every_hours'].' hours')
                .' at :'.str_pad((string) (int) ($schedule['at_minute'] ?? 0), 2, '0', STR_PAD_LEFT).$hours.$weekdays,
            'daily' => "Daily at {$time}{$weekdays}",
            'weekly' => 'Weekly on '.implode(', ', array_map(fn ($d) => self::DAYS[(int) $d] ?? $d, $this->sortedDays($schedule)))." at {$time}",
            'monthly' => 'Monthly on '.(($schedule['day_of_month'] ?? 1) === 'L' ? 'the last day' : 'day '.(int) ($schedule['day_of_month'] ?? 1))." at {$time}",
            'cron' => 'Cron: '.($schedule['expression'] ?? ''),
            default => $frequency,
        };
    }

    private function minutesCron(array $schedule, string $dow): string
    {
        $every = (int) ($schedule['every_minutes'] ?? 15);
        if (! in_array($every, self::MINUTE_INTERVALS, true)) {
            throw new InvalidArgumentException('Choose a valid minute interval.');
        }

        return ($every === 1 ? '*' : "*/{$every}").' '.$this->hours($schedule).' * * '.$dow;
    }

    private function hourlyCron(array $schedule, string $dow): string
    {
        $every = (int) ($schedule['every_hours'] ?? 1);
        $minute = (int) ($schedule['at_minute'] ?? 0);
        if (! in_array($every, self::HOUR_INTERVALS, true) || $minute < 0 || $minute > 59) {
            throw new InvalidArgumentException('Choose a valid hour interval and minute.');
        }

        $hours = $this->hours($schedule);

        return $minute.' '.($every === 1 ? $hours : "{$hours}/{$every}").' * * '.$dow;
    }

    /**
     * The hour field for an optional active window [from_hour, until_hour).
     */
    private function hours(array $schedule): string
    {
        $from = $schedule['from_hour'] ?? null;
        $until = $schedule['until_hour'] ?? null;

        if ($from === null || $from === '' || $until === null || $until === '') {
            return '*';
        }

        $from = (int) $from;
        $until = (int) $until;

        if ($from < 0 || $until > 24 || $until <= $from) {
            throw new InvalidArgumentException('The active hours must end after they start.');
        }

        return $until - 1 === $from ? (string) $from : $from.'-'.($until - 1);
    }

    private function atTime(array $schedule): string
    {
        [$hour, $minute] = $this->parseTime($schedule['time'] ?? null);

        return "{$minute} {$hour}";
    }

    /**
     * @return array{int, int}
     */
    private function parseTime(?string $time): array
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})/', (string) $time, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            throw new InvalidArgumentException('Choose the time of day.');
        }

        return [(int) $m[1], (int) $m[2]];
    }

    private function days(array $schedule): string
    {
        $days = $this->sortedDays($schedule);
        if ($days === []) {
            throw new InvalidArgumentException('Choose at least one day of the week.');
        }

        return implode(',', $days);
    }

    /**
     * @return list<int>
     */
    private function sortedDays(array $schedule): array
    {
        $days = array_values(array_unique(array_filter(
            array_map('intval', (array) ($schedule['days'] ?? [])),
            fn (int $d) => $d >= 0 && $d <= 6
        )));
        sort($days);

        return $days;
    }

    private function dayOfMonth(array $schedule): string
    {
        $day = $schedule['day_of_month'] ?? 1;
        if ($day === 'L') {
            return 'L';
        }
        if ((int) $day < 1 || (int) $day > 28) {
            throw new InvalidArgumentException('Choose a day of the month between 1 and 28, or the last day.');
        }

        return (string) (int) $day;
    }

    private function timeLabel(array $schedule): string
    {
        try {
            [$hour, $minute] = $this->parseTime($schedule['time'] ?? null);

            return sprintf('%02d:%02d', $hour, $minute);
        } catch (InvalidArgumentException) {
            return '?';
        }
    }

    private function hoursLabel(array $schedule): string
    {
        $from = $schedule['from_hour'] ?? null;
        $until = $schedule['until_hour'] ?? null;

        if ($from === null || $from === '' || $until === null || $until === '') {
            return '';
        }

        return sprintf(', %02d:00-%02d:00', (int) $from, (int) $until);
    }
}
