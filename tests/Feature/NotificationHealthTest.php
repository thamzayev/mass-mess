<?php

namespace Tests\Feature;

use App\Filament\Resources\ScheduledNotificationResource\Pages\ListScheduledNotifications;
use App\Models\User;
use App\Services\Notifications\NotificationHealth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\CreatesScheduledNotifications;
use Tests\TestCase;

class NotificationHealthTest extends TestCase
{
    use CreatesScheduledNotifications, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database', 'massmess.panel_allowed_email_domains' => []]);
        $this->useFakeDatabaseDriver();
        $this->user = User::factory()->create();
    }

    public function test_reports_a_missing_scheduler_until_it_runs(): void
    {
        $this->makeNotification($this->user);
        $health = app(NotificationHealth::class);

        $this->assertStringContainsString('The scheduler has never checked', implode(' ', $health->problems()));

        Queue::fake();
        $this->artisan('notifications:dispatch-due')->assertSuccessful();
        $this->assertSame([], $health->problems());

        // The scheduler stopped.
        $this->travel(10)->minutes();
        $this->assertStringContainsString('has not checked for due notifications since', implode(' ', $health->problems()));
    }

    public function test_no_scheduler_warning_without_active_notifications(): void
    {
        $this->makeNotification($this->user, ['is_active' => false]);

        $this->assertSame([], app(NotificationHealth::class)->problems());
    }

    public function test_reports_jobs_no_worker_takes(): void
    {
        NotificationHealth::recordSchedulerHeartbeat();
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\RunScheduledNotificationJob']),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subMinutes(10)->getTimestamp(),
            'created_at' => now()->subMinutes(10)->getTimestamp(),
        ]);

        $problems = implode(' ', app(NotificationHealth::class)->problems());

        $this->assertStringContainsString('No queue worker is taking jobs: 1 job(s) waiting', $problems);
        $this->assertSame(1, app(NotificationHealth::class)->queueBacklog()['scheduled_runs']);
    }

    public function test_diagnose_command_and_panel_warning(): void
    {
        $notification = $this->makeNotification($this->user);
        $this->travel(1)->hours(); // overdue, scheduler never ran

        $this->artisan('notifications:diagnose')
            ->expectsOutputToContain('overdue: the scheduler is not picking it up')
            ->expectsOutputToContain('The scheduler has never checked')
            ->assertFailed();

        Filament::setCurrentPanel('admin');
        $this->actingAs($this->user);

        Livewire::test(ListScheduledNotifications::class)
            ->assertSee('Scheduled notifications are not running')
            ->assertSee('schedule:run');

        NotificationHealth::recordSchedulerHeartbeat();

        Livewire::test(ListScheduledNotifications::class)
            ->assertDontSee('Scheduled notifications are not running')
            ->assertSee($notification->name);
    }
}
