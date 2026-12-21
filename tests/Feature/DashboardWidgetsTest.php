<?php

namespace Tests\Feature;

use App\Filament\Widgets\ScheduledNotificationEmailsChart;
use App\Filament\Widgets\ScheduledNotificationStatsOverview;
use App\Models\Email;
use App\Models\ScheduledNotificationRun;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesScheduledNotifications;
use Tests\TestCase;

class DashboardWidgetsTest extends TestCase
{
    use CreatesScheduledNotifications, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['massmess.panel_allowed_email_domains' => []]);
        Filament::setCurrentPanel('admin');
        $this->user = User::factory()->create(['email' => 'me@example.test']);
        $this->actingAs($this->user);
    }

    private function seedEmails(User $user, array $statuses): void
    {
        $run = $this->makeNotification($user)->runs()->create([
            'trigger' => 'manual',
            'status' => ScheduledNotificationRun::STATUS_FAILED,
            'started_at' => now(),
        ]);

        foreach ($statuses as $status) {
            $email = Email::create([
                'scheduled_notification_run_id' => $run->id,
                'user_id' => $user->id,
                'to_address' => 'a@example.test',
                'subject' => 'Hi',
                'body' => 'Hi',
                'attachments' => [],
                'status' => $status,
                'sent_at' => $status === 'sent' ? now() : null,
            ]);
            if ($status === 'pending') {
                $email->forceFill(['created_at' => now()->subHour()])->saveQuietly();
            }
        }
    }

    public function test_dashboard_shows_notification_widgets_and_not_the_default_ones(): void
    {
        $widgets = Filament::getCurrentPanel()->getWidgets();

        $this->assertContains(ScheduledNotificationStatsOverview::class, $widgets);
        $this->assertContains(ScheduledNotificationEmailsChart::class, $widgets);
        $this->assertNotContains(AccountWidget::class, $widgets);
        $this->assertNotContains(FilamentInfoWidget::class, $widgets);

        $this->get('/admin')->assertOk();
    }

    public function test_stats_count_only_the_users_own_notifications(): void
    {
        $this->seedEmails($this->user, ['sent', 'sent', 'failed', 'pending']);
        $this->seedEmails(User::factory()->create(), ['sent', 'sent', 'sent']);

        Livewire::test(ScheduledNotificationStatsOverview::class)
            ->assertSee('E-mails sent, last 30 days')
            ->assertSee('1 failed')
            ->assertSee('is the queue worker running?')
            ->assertDontSee('3 failed');
    }

    public function test_chart_counts_sent_and_failed_per_day(): void
    {
        $this->seedEmails($this->user, ['sent', 'sent', 'failed', 'pending']);
        $this->seedEmails(User::factory()->create(), ['sent']);

        $chart = Livewire::test(ScheduledNotificationEmailsChart::class)->instance();
        $data = (fn () => $this->getData())->call($chart);

        $this->assertCount(30, $data['labels']);
        $this->assertSame(2, array_sum($data['datasets'][0]['data']));
        $this->assertSame(1, array_sum($data['datasets'][1]['data']));
        $this->assertSame(2, end($data['datasets'][0]['data']));
    }
}
