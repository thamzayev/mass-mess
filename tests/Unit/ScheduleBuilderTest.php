<?php

namespace Tests\Unit;

use App\Services\Notifications\ScheduleBuilder;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduleBuilderTest extends TestCase
{
    public static function schedules(): array
    {
        return [
            'every 15 minutes' => [['frequency' => 'minutes', 'every_minutes' => 15], '*/15 * * * *'],
            'every minute, office hours, weekdays' => [['frequency' => 'minutes', 'every_minutes' => 1, 'from_hour' => 8, 'until_hour' => 18, 'weekdays_only' => true], '* 8-17 * * 1-5'],
            'hourly at :30' => [['frequency' => 'hourly', 'every_hours' => 1, 'at_minute' => 30], '30 * * * *'],
            'every 2 hours in a window' => [['frequency' => 'hourly', 'every_hours' => 2, 'at_minute' => 0, 'from_hour' => 8, 'until_hour' => 18], '0 8-17/2 * * *'],
            'daily' => [['frequency' => 'daily', 'time' => '07:45:00'], '45 7 * * *'],
            'daily on weekdays' => [['frequency' => 'daily', 'time' => '07:45', 'weekdays_only' => true], '45 7 * * 1-5'],
            'weekly' => [['frequency' => 'weekly', 'time' => '09:00', 'days' => ['5', '1']], '0 9 * * 1,5'],
            'monthly, last day' => [['frequency' => 'monthly', 'time' => '18:00', 'day_of_month' => 'L'], '0 18 L * *'],
            'cron' => [['frequency' => 'cron', 'expression' => ' */10  7-19 * * 1-5 '], '*/10 7-19 * * 1-5'],
        ];
    }

    #[DataProvider('schedules')]
    public function test_builds_cron_expressions(array $schedule, string $expected): void
    {
        $this->assertSame($expected, app(ScheduleBuilder::class)->toCron($schedule));
    }

    public static function invalidSchedules(): array
    {
        return [
            [['frequency' => 'minutes', 'every_minutes' => 7]],
            [['frequency' => 'minutes', 'every_minutes' => 5, 'from_hour' => 18, 'until_hour' => 8]],
            [['frequency' => 'daily']],
            [['frequency' => 'weekly', 'time' => '09:00', 'days' => []]],
            [['frequency' => 'monthly', 'time' => '09:00', 'day_of_month' => 31]],
            [['frequency' => 'cron', 'expression' => 'every day']],
        ];
    }

    #[DataProvider('invalidSchedules')]
    public function test_rejects_invalid_schedules(array $schedule): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(ScheduleBuilder::class)->toCron($schedule);
    }

    public function test_next_run_uses_the_schedule_timezone(): void
    {
        config(['app.timezone' => 'UTC']);
        $from = CarbonImmutable::parse('2026-12-07 05:00:00', 'UTC'); // 09:00 in Baku (UTC+4)

        $next = app(ScheduleBuilder::class)->nextRunAt('30 9 * * *', 'Asia/Baku', $from);

        $this->assertSame('2026-12-07 05:30:00', $next->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $next->timezoneName);
    }

    public function test_describes_schedules(): void
    {
        $builder = app(ScheduleBuilder::class);

        $this->assertSame('Every 15 minutes, 08:00-18:00, Mon-Fri', $builder->describe(['frequency' => 'minutes', 'every_minutes' => 15, 'from_hour' => 8, 'until_hour' => 18, 'weekdays_only' => true]));
        $this->assertSame('Weekly on Mon, Fri at 09:00', $builder->describe(['frequency' => 'weekly', 'time' => '09:00', 'days' => [5, 1]]));
    }
}
