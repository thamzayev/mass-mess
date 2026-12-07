<?php

namespace Tests\Feature;

use App\Jobs\RunScheduledNotificationJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesScheduledNotifications;
use Tests\TestCase;

class DispatchDueNotificationsTest extends TestCase
{
    use CreatesScheduledNotifications, RefreshDatabase;

    public function test_queues_due_notifications_once_and_moves_their_next_run(): void
    {
        Queue::fake();
        $this->useFakeDatabaseDriver();
        $this->travelTo('2026-12-07 10:07:00');
        $user = User::factory()->create();

        $due = $this->makeNotification($user); // every 15 minutes -> 10:15
        $inactive = $this->makeNotification($user, ['is_active' => false]);
        $later = $this->makeNotification($user, ['schedule' => ['frequency' => 'daily', 'time' => '18:00'], 'timezone' => 'UTC']);

        $this->assertSame('2026-12-07 10:15:00', $due->next_run_at->format('Y-m-d H:i:s'));
        $this->assertNull($inactive->next_run_at);

        $this->travelTo('2026-12-07 10:15:20');
        $this->artisan('notifications:dispatch-due')->assertSuccessful();
        $this->artisan('notifications:dispatch-due')->assertSuccessful();

        Queue::assertPushed(RunScheduledNotificationJob::class, 1);
        Queue::assertPushed(RunScheduledNotificationJob::class, fn ($job) => $job->notificationId === $due->id
            && $job->trigger === 'schedule'
            && str_starts_with($job->scheduledFor, '2026-12-07T10:15:00'));
        $this->assertSame('2026-12-07 10:30:00', $due->refresh()->next_run_at->format('Y-m-d H:i:s'));
        // 18:00 in the notification's timezone (UTC), whatever the application timezone is.
        $this->assertSame('2026-12-07 18:00:00', $later->refresh()->next_run_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
    }

    public function test_missed_runs_are_not_caught_up(): void
    {
        Queue::fake();
        $this->useFakeDatabaseDriver();
        $this->travelTo('2026-12-07 10:07:00');
        $notification = $this->makeNotification(User::factory()->create());

        // The scheduler was down for hours.
        $this->travelTo('2026-12-07 15:41:00');
        $this->artisan('notifications:dispatch-due');

        Queue::assertPushed(RunScheduledNotificationJob::class, 1);
        $this->assertSame('2026-12-07 15:45:00', $notification->refresh()->next_run_at->format('Y-m-d H:i:s'));
    }

    public function test_the_command_is_scheduled_every_minute(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('notifications:dispatch-due')
            ->assertSuccessful();
    }
}
