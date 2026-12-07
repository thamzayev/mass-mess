<?php

namespace Tests\Feature;

use App\Jobs\RunScheduledNotificationJob;
use App\Models\Email;
use App\Models\ScheduledNotification;
use App\Models\ScheduledNotificationRun;
use App\Models\User;
use App\Notifications\ScheduledNotificationFailed;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Transport\NullTransport;
use Tests\Concerns\CreatesScheduledNotifications;
use Tests\Support\FakeExternalDatabaseDriver;
use Tests\TestCase;

class RunScheduledNotificationJobTest extends TestCase
{
    use CreatesScheduledNotifications, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useFakeDatabaseDriver();

        // SmtpMailer builds "dynamic_smtp_{id}" mailers: give them a transport that sends nothing.
        $this->app->resolving('mail.manager', function ($manager) {
            $manager->extend('smtp', fn () => new NullTransport);
        });
    }

    private function runNotification(ScheduledNotification $notification, string $trigger = 'schedule'): ScheduledNotificationRun
    {
        RunScheduledNotificationJob::dispatchSync($notification->id, $trigger);

        return $notification->runs()->latest('id')->firstOrFail();
    }

    public function test_combines_purchase_orders_with_lines_per_approver(): void
    {
        Event::fake([MessageSent::class]);
        $user = User::factory()->create();
        FakeExternalDatabaseDriver::willReturn([
            ['APPROVER_EMAIL' => 'ann@example.test', 'APPROVER' => 'Ann', 'PO_NUMBER' => 'PO-1', 'VENDOR' => 'Acme', 'ITEM' => 'Paper', 'QTY' => '10'],
            ['APPROVER_EMAIL' => 'ann@example.test', 'APPROVER' => 'Ann', 'PO_NUMBER' => 'PO-1', 'VENDOR' => 'Acme', 'ITEM' => 'Pens', 'QTY' => '5'],
            ['APPROVER_EMAIL' => 'bob@example.test', 'APPROVER' => 'Bob', 'PO_NUMBER' => 'PO-2', 'VENDOR' => 'Globex', 'ITEM' => 'Desk', 'QTY' => '1'],
            ['APPROVER_EMAIL' => 'ANN@example.test ', 'APPROVER' => 'Ann', 'PO_NUMBER' => 'PO-3', 'VENDOR' => '<Initech>', 'ITEM' => 'Chair', 'QTY' => '4'],
        ]);

        $notification = $this->makeNotification($user, [
            'send_mode' => ScheduledNotification::MODE_PER_RECIPIENT,
            'group_by_column' => 'PO_NUMBER',
            'email_to' => '[[ APPROVER_EMAIL ]]',
            'email_subject' => '[[ APPROVER ]], [[ _group_count ]] PO(s) to approve',
            'email_body' => '<p>Hi [[ APPROVER ]]</p><p>[[ GROUPS ]]</p><h3>[[ PO_NUMBER ]] [[ VENDOR ]]</h3>[[ TABLE ITEM, QTY ]]<p>[[ ENDGROUPS ]]</p>',
        ]);

        $run = $this->runNotification($notification);

        $this->assertSame(ScheduledNotificationRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(4, $run->rows_fetched);
        $this->assertSame(2, $run->emails_count);
        $this->assertSame(2, $run->sent_count);
        $this->assertNotNull($run->finished_at);

        $ann = Email::where('scheduled_notification_run_id', $run->id)->where('to_address', 'ann@example.test')->sole();
        $this->assertNull($ann->email_batch_id);
        $this->assertSame('sent', $ann->status);
        $this->assertSame('Ann, 2 PO(s) to approve', $ann->subject);
        $this->assertStringContainsString('<h3>PO-1 Acme</h3>', $ann->body);
        $this->assertStringContainsString('<h3>PO-3 &lt;Initech&gt;</h3>', $ann->body);
        $this->assertStringContainsString('>Pens</td>', $ann->body);
        $this->assertStringNotContainsString('Desk', $ann->body);

        $notification->refresh();
        $this->assertSame(ScheduledNotificationRun::STATUS_COMPLETED, $notification->last_status);
        $this->assertNotNull($notification->last_success_at);
        Event::assertDispatchedTimes(MessageSent::class, 2);
    }

    public function test_one_email_per_row_and_invalid_addresses_are_reported(): void
    {
        $user = User::factory()->create();
        FakeExternalDatabaseDriver::willReturn([
            ['DOC_ID' => '1', 'EMAIL' => 'ann@example.test'],
            ['DOC_ID' => '2', 'EMAIL' => 'not-an-address'],
            ['DOC_ID' => '3', 'EMAIL' => null],
        ]);

        $run = $this->runNotification($this->makeNotification($user));

        $this->assertSame(ScheduledNotificationRun::STATUS_COMPLETED_WITH_ERRORS, $run->status);
        $this->assertSame(3, $run->emails_count);
        $this->assertSame(1, $run->sent_count);
        $this->assertSame(2, $run->failed_count);
        $this->assertSame('Invalid To address: "not-an-address".', Email::where('subject', 'Document 2')->sole()->error_message);
        $this->assertSame('(none)', Email::where('subject', 'Document 3')->sole()->to_address);
    }

    public function test_no_rows_means_nothing_to_send(): void
    {
        $notification = $this->makeNotification(User::factory()->create());

        $run = $this->runNotification($notification);

        $this->assertSame(ScheduledNotificationRun::STATUS_NO_DATA, $run->status);
        $this->assertSame(0, Email::count());
        $this->assertSame(ScheduledNotificationRun::STATUS_NO_DATA, $notification->refresh()->last_status);
    }

    public function test_query_window_bindings_are_passed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:07:00', 'UTC'));
        $notification = $this->makeNotification(User::factory()->create(), [
            'query' => 'SELECT * FROM docs WHERE created_at > :last_run_at AND created_at <= :run_at',
            'timezone' => 'America/New_York', // UTC-5 in December
        ]);

        $this->runNotification($notification);

        // First run: the window starts at the previous scheduled time (every 15 minutes), in the notification's timezone.
        $this->assertSame([
            'run_at' => '2026-12-07 05:07:00',
            'last_run_at' => '2026-12-07 05:00:00',
        ], FakeExternalDatabaseDriver::$queries[0]['bindings']);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:30:00', 'UTC'));
        $this->runNotification($notification->refresh());

        // Next runs start where the last successful run started.
        $this->assertSame('2026-12-07 05:07:00', FakeExternalDatabaseDriver::$queries[1]['bindings']['last_run_at']);
    }

    public function test_too_many_rows_fails_without_sending(): void
    {
        Notification::fake();
        config(['massmess.scheduled_notifications.max_rows' => 2]);
        $user = User::factory()->create();
        FakeExternalDatabaseDriver::willReturn(array_fill(0, 3, ['DOC_ID' => '1', 'EMAIL' => 'a@example.test']));

        $run = $this->runNotification($this->makeNotification($user));

        $this->assertSame(ScheduledNotificationRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('more than 2 rows', $run->error_message);
        $this->assertSame(0, Email::count());
        Notification::assertSentTo($user, ScheduledNotificationFailed::class);
    }

    public function test_pauses_after_repeated_failures_and_notifies_on_first_and_last(): void
    {
        Notification::fake();
        config(['massmess.scheduled_notifications.pause_after_failures' => 3]);
        FakeExternalDatabaseDriver::$error = 'ORA-12541: TNS:no listener';
        $user = User::factory()->create();
        $notification = $this->makeNotification($user);

        $this->runNotification($notification);
        $this->runNotification($notification);
        $this->assertTrue($notification->refresh()->is_active);
        $this->runNotification($notification);

        $notification->refresh();
        $this->assertFalse($notification->is_active);
        $this->assertNull($notification->next_run_at);
        $this->assertSame(3, $notification->consecutive_failures);
        $this->assertSame('ORA-12541: TNS:no listener', $notification->runs()->latest('id')->first()->error_message);
        Notification::assertSentToTimes($user, ScheduledNotificationFailed::class, 2);

        // A paused notification no longer runs on schedule, but can still be run by hand.
        $this->runNotification($notification);
        $this->assertSame(3, $notification->runs()->count());
    }

    public function test_unique_key_sends_each_record_once(): void
    {
        $user = User::factory()->create();
        $notification = $this->makeNotification($user, [
            'unique_key_column' => 'doc_id',
            'send_mode' => ScheduledNotification::MODE_PER_RECIPIENT,
            'email_subject' => '[[ _row_count ]] new document(s)',
        ]);

        FakeExternalDatabaseDriver::willReturn([
            ['DOC_ID' => '1', 'EMAIL' => 'ann@example.test'],
            ['DOC_ID' => '2', 'EMAIL' => 'ann@example.test'],
        ]);
        $first = $this->runNotification($notification);
        $this->assertSame('2 new document(s)', Email::where('scheduled_notification_run_id', $first->id)->sole()->subject);

        FakeExternalDatabaseDriver::willReturn([
            ['DOC_ID' => '1', 'EMAIL' => 'ann@example.test'],
            ['DOC_ID' => '2', 'EMAIL' => 'ann@example.test'],
            ['DOC_ID' => '3', 'EMAIL' => 'ann@example.test'],
        ]);
        $second = $this->runNotification($notification);
        $this->assertSame(2, $second->rows_skipped);
        $this->assertSame('1 new document(s)', Email::where('scheduled_notification_run_id', $second->id)->sole()->subject);

        // Nothing new: nothing is sent.
        $third = $this->runNotification($notification);
        $this->assertSame(ScheduledNotificationRun::STATUS_NO_DATA, $third->status);

        // Records whose e-mail failed are sent again; pruned e-mails still count as sent.
        Email::where('scheduled_notification_run_id', $second->id)->update(['status' => 'failed']);
        Email::where('scheduled_notification_run_id', $first->id)->delete();
        $fourth = $this->runNotification($notification);
        $this->assertSame('1 new document(s)', Email::where('scheduled_notification_run_id', $fourth->id)->sole()->subject);
    }

    public function test_unknown_unique_key_column_fails_the_run(): void
    {
        FakeExternalDatabaseDriver::willReturn([['DOC_ID' => '1', 'EMAIL' => 'ann@example.test']]);

        $run = $this->runNotification($this->makeNotification(User::factory()->create(), ['unique_key_column' => 'MISSING']));

        $this->assertSame(ScheduledNotificationRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('"MISSING" is not in the query result', $run->error_message);
    }

    public function test_connection_of_another_user_is_refused(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        FakeExternalDatabaseDriver::willReturn([['DOC_ID' => '1', 'EMAIL' => 'ann@example.test']]);
        $notification = $this->makeNotification($owner, ['database_connection_id' => $this->makeConnection($other)->id]);

        $run = $this->runNotification($notification);

        $this->assertSame(ScheduledNotificationRun::STATUS_FAILED, $run->status);
        $this->assertSame([], FakeExternalDatabaseDriver::$queries);
    }

    public function test_inactive_notifications_do_not_run_on_schedule(): void
    {
        $notification = $this->makeNotification(User::factory()->create(), ['is_active' => false]);

        RunScheduledNotificationJob::dispatchSync($notification->id, 'schedule');

        $this->assertSame(0, $notification->runs()->count());
    }

    public function test_write_queries_are_refused_before_reaching_the_database(): void
    {
        $run = $this->runNotification($this->makeNotification(User::factory()->create(), ['query' => 'DELETE FROM docs']));

        $this->assertSame(ScheduledNotificationRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('Only SELECT queries are allowed', $run->error_message);
        $this->assertSame([], FakeExternalDatabaseDriver::$queries);
    }

    public function test_old_runs_are_pruned_with_their_emails(): void
    {
        config(['massmess.scheduled_notifications.retention_days' => 30]);
        FakeExternalDatabaseDriver::willReturn([['DOC_ID' => '1', 'EMAIL' => 'ann@example.test']]);
        $notification = $this->makeNotification(User::factory()->create());

        $this->travelTo(now()->subDays(31));
        $this->runNotification($notification);
        $this->travelBack();
        $this->runNotification($notification);

        $this->artisan('model:prune', ['--model' => [ScheduledNotificationRun::class]])->assertSuccessful();

        $this->assertSame(1, $notification->runs()->count());
        $this->assertSame(1, Email::count());
    }
}
