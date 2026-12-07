<?php

namespace Tests\Feature;

use App\Filament\Resources\DatabaseConnectionResource;
use App\Filament\Resources\DatabaseConnectionResource\Pages\CreateDatabaseConnection;
use App\Filament\Resources\DatabaseConnectionResource\Pages\EditDatabaseConnection;
use App\Filament\Resources\ScheduledNotificationResource;
use App\Filament\Resources\ScheduledNotificationResource\Pages\CreateScheduledNotification;
use App\Filament\Resources\ScheduledNotificationResource\Pages\EditScheduledNotification;
use App\Filament\Resources\ScheduledNotificationResource\Pages\ListScheduledNotifications;
use App\Filament\Resources\ScheduledNotificationResource\RelationManagers\EmailsRelationManager;
use App\Filament\Resources\ScheduledNotificationResource\RelationManagers\RunsRelationManager;
use App\Filament\Resources\SmtpConfigurationResource\Pages\EditSmtpConfiguration;
use App\Jobs\RunScheduledNotificationJob;
use App\Models\DatabaseConnection;
use App\Models\ScheduledNotification;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Mailer\Transport\NullTransport;
use Tests\Concerns\CreatesScheduledNotifications;
use Tests\Support\FakeExternalDatabaseDriver;
use Tests\TestCase;

class ScheduledNotificationPanelTest extends TestCase
{
    use CreatesScheduledNotifications, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['massmess.panel_allowed_email_domains' => []]);
        Filament::setCurrentPanel('admin');
        $this->useFakeDatabaseDriver();
        $this->user = User::factory()->create(['email' => 'me@example.test']);
        $this->actingAs($this->user);
    }

    private function poRows(): array
    {
        return [
            ['APPROVER_EMAIL' => 'ann@example.test', 'PO_NUMBER' => 'PO-1', 'VENDOR' => 'Acme', 'ITEM' => 'Paper', 'QTY' => '10'],
            ['APPROVER_EMAIL' => 'ann@example.test', 'PO_NUMBER' => 'PO-1', 'VENDOR' => 'Acme', 'ITEM' => 'Pens', 'QTY' => '5'],
            ['APPROVER_EMAIL' => 'bob@example.test', 'PO_NUMBER' => 'PO-2', 'VENDOR' => 'Globex', 'ITEM' => 'Desk', 'QTY' => '1'],
        ];
    }

    public function test_pages_render_for_the_owner(): void
    {
        $notification = $this->makeNotification($this->user);

        foreach ([
            DatabaseConnectionResource::getUrl('index'),
            DatabaseConnectionResource::getUrl('create'),
            DatabaseConnectionResource::getUrl('edit', ['record' => $notification->database_connection_id]),
            ScheduledNotificationResource::getUrl('index'),
            ScheduledNotificationResource::getUrl('create'),
            ScheduledNotificationResource::getUrl('edit', ['record' => $notification]),
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_records_of_other_users_are_hidden(): void
    {
        $other = User::factory()->create();
        $notification = $this->makeNotification($other);

        $this->get(ScheduledNotificationResource::getUrl('edit', ['record' => $notification]))->assertNotFound();
        $this->get(DatabaseConnectionResource::getUrl('edit', ['record' => $notification->database_connection_id]))->assertNotFound();

        Livewire::test(ListScheduledNotifications::class)->assertCanNotSeeTableRecords([$notification]);
    }

    public function test_creates_a_database_connection_without_exposing_the_password(): void
    {
        Livewire::test(CreateDatabaseConnection::class)
            ->fillForm([
                'name' => 'ERP',
                'driver' => 'oracle',
                'options.connect_by' => 'service_name',
                'host' => 'erp-db.example.test',
                'port' => 1521,
                'database' => 'ERPPDB',
                'username' => 'notify_reader',
                'password' => 'secret-db-password',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $connection = DatabaseConnection::sole();
        $this->assertSame($this->user->id, $connection->user_id);
        $this->assertSame('secret-db-password', $connection->password);
        $this->assertNotSame('secret-db-password', $connection->getRawOriginal('password'));

        Livewire::test(EditDatabaseConnection::class, ['record' => $connection->id])
            ->assertFormSet(['password' => null, 'username' => 'notify_reader'])
            ->fillForm(['name' => 'ERP prod'])
            ->call('save')
            ->assertHasNoFormErrors();

        // An empty password field keeps the stored password.
        $this->assertSame('secret-db-password', $connection->refresh()->password);
    }

    public function test_connection_and_smtp_in_use_cannot_be_deleted(): void
    {
        $notification = $this->makeNotification($this->user);

        Livewire::test(EditDatabaseConnection::class, ['record' => $notification->database_connection_id])
            ->assertActionHidden('delete');
        Livewire::test(EditSmtpConfiguration::class, ['record' => $notification->smtp_configuration_id])
            ->assertActionHidden('delete');

        $unused = $this->makeConnection($this->user);
        Livewire::test(EditDatabaseConnection::class, ['record' => $unused->id])
            ->callAction('delete');
        $this->assertModelMissing($unused);
    }

    public function test_oracle_connection_test_reports_a_missing_extension_or_driver_error(): void
    {
        $connection = $this->makeConnection($this->user, ['driver' => 'oracle']);

        Livewire::test(EditDatabaseConnection::class, ['record' => $connection->id])
            ->callAction('test')
            ->assertNotified();

        $connection->refresh();
        $this->assertNotNull($connection->last_tested_at);
        if (! function_exists('oci_new_connect')) {
            $this->assertFalse($connection->last_test_succeeded);
            $this->assertStringContainsString('oci8 extension is not installed', $connection->last_test_message);
        }
    }

    public function test_creates_a_notification_with_the_wizard(): void
    {
        FakeExternalDatabaseDriver::willReturn($this->poRows());
        config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'gemini-test']);
        $aiBody = '<p>[[ GROUPS ]]</p><h3>PO [[ PO_NUMBER ]] from [[ VENDOR ]]</h3>'
            .'<table><tr><th>Item</th><th>Qty</th></tr><tr><td>[[ ROWS ]][[ ITEM ]]</td><td>[[ QTY ]][[ ENDROWS ]]</td></tr></table>'
            .'<p>[[ ENDGROUPS ]]</p><script>alert(1)</script>';
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode([
                'subject' => 'You have [[ _group_count ]] purchase orders to approve',
                'body' => $aiBody,
            ])]]], 'finishReason' => 'STOP']],
        ])]);
        $connection = $this->makeConnection($this->user);
        $smtp = $this->makeSmtp($this->user);

        Livewire::test(CreateScheduledNotification::class)
            ->fillForm([
                'name' => 'PO approvals',
                'database_connection_id' => $connection->id,
                'query' => 'SELECT * FROM po_lines WHERE created_at > :last_run_at;',
            ])
            ->goToNextWizardStep()
            ->assertHasNoFormErrors()
            // The query's columns are now known to the next steps.
            ->assertFormSet(['columns' => ['APPROVER_EMAIL', 'PO_NUMBER', 'VENDOR', 'ITEM', 'QTY']])
            ->fillForm([
                'send_mode' => ScheduledNotification::MODE_PER_RECIPIENT,
                'group_by_column' => 'PO_NUMBER',
                'email_to' => '[[ APPROVER_EMAIL ]]',
            ])
            ->goToNextWizardStep()
            ->fillForm(['smtp_configuration_id' => $smtp->id])
            ->callAction(TestAction::make('generateTemplate')->schemaComponent('email_body'), [
                'instructions' => 'List the POs waiting for approval with their lines.',
                'include_data' => true,
            ])
            ->assertHasNoFormErrors()
            ->assertFormSet(['email_subject' => 'You have [[ _group_count ]] purchase orders to approve'])
            ->goToNextWizardStep()
            ->fillForm([
                'schedule.frequency' => 'minutes',
                'schedule.every_minutes' => 30,
                'schedule.from_hour' => 8,
                'schedule.until_hour' => 18,
                'schedule.weekdays_only' => true,
                'timezone' => 'Asia/Baku',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $notification = ScheduledNotification::sole();
        $this->assertSame($this->user->id, $notification->user_id);
        $this->assertSame('*/30 8-17 * * 1-5', $notification->cron_expression);
        $this->assertNotNull($notification->next_run_at);
        $this->assertStringContainsString('[[ GROUPS ]]', $notification->email_body);
        $this->assertStringContainsString('[[ VENDOR ]]', $notification->email_body); // header column
        $this->assertStringContainsString('[[ ROWS ]][[ ITEM ]]', $notification->email_body); // line columns
        $this->assertStringNotContainsString('<script', $notification->email_body); // sanitized

        // Gemini got the instructions, the mode, the columns and the sample rows.
        Http::assertSent(function (Request $request) {
            $message = $request['contents'][0]['parts'][0]['text'];

            return str_contains($request->url(), '/models/gemini-test:generateContent')
                && $request->header('x-goog-api-key') === ['test-key']
                && str_contains($message, 'List the POs waiting for approval with their lines.')
                && str_contains($message, 'Mode: per_recipient')
                && str_contains($message, 'Group-by column: PO_NUMBER')
                && str_contains($message, 'Address columns (do not show): APPROVER_EMAIL')
                && str_contains($message, '"VENDOR": "Acme"');
        });
    }

    public function test_ai_generation_without_a_key_changes_nothing(): void
    {
        config(['services.gemini.key' => null]);
        Http::fake();
        $notification = $this->makeNotification($this->user);

        Livewire::test(EditScheduledNotification::class, ['record' => $notification->id])
            ->callAction(TestAction::make('generateTemplate')->schemaComponent('email_body'), ['instructions' => 'Anything'])
            ->assertNotified('AI generation is not set up')
            ->assertFormSet(['email_body' => $notification->email_body]);

        Http::assertNothingSent();
    }

    public function test_ai_generation_reports_gemini_errors(): void
    {
        FakeExternalDatabaseDriver::willReturn([['EMAIL' => 'a@example.test', 'DOC_ID' => 1]]);
        config(['services.gemini.key' => 'bad-key']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid.']], 400)]);
        $notification = $this->makeNotification($this->user);

        Livewire::test(EditScheduledNotification::class, ['record' => $notification->id])
            ->callAction(TestAction::make('generateTemplate')->schemaComponent('email_body'), ['instructions' => 'Anything'])
            ->assertNotified('The message was not generated')
            ->assertFormSet(['email_body' => $notification->email_body]);
    }

    public function test_connection_of_another_user_cannot_be_used(): void
    {
        $foreign = $this->makeConnection(User::factory()->create());

        Livewire::test(EditScheduledNotification::class, ['record' => $this->makeNotification($this->user)->id])
            ->fillForm(['database_connection_id' => $foreign->id])
            ->call('save')
            ->assertHasFormErrors(['database_connection_id']);
    }

    public function test_previews_and_test_email(): void
    {
        Event::fake([MessageSent::class]);
        $this->app->resolving('mail.manager', fn ($manager) => $manager->extend('smtp', fn () => new NullTransport));
        FakeExternalDatabaseDriver::willReturn($this->poRows());

        $notification = $this->makeNotification($this->user, [
            'send_mode' => ScheduledNotification::MODE_PER_RECIPIENT,
            'group_by_column' => 'PO_NUMBER',
            'email_to' => '[[ APPROVER_EMAIL ]]',
            'email_subject' => '[[ _row_count ]] lines',
            'email_body' => '<p>[[ GROUPS ]]</p><h3>[[ PO_NUMBER ]]</h3>[[ TABLE ITEM, QTY ]]<p>[[ ENDGROUPS ]]</p>',
        ]);

        Livewire::test(EditScheduledNotification::class, ['record' => $notification->id])
            ->mountAction(TestAction::make('previewData')->schemaComponent('query'))
            ->assertMountedActionModalSee(['Paper', 'PO_NUMBER']);

        Livewire::test(EditScheduledNotification::class, ['record' => $notification->id])
            ->mountAction(TestAction::make('previewEmail')->schemaComponent('email_body'))
            ->assertMountedActionModalSeeHtml('make <strong>2</strong> e-mail(s)')
            ->assertMountedActionModalSee(['2 lines', 'ann@example.test', 'bob@example.test']);

        Livewire::test(EditScheduledNotification::class, ['record' => $notification->id])
            ->callAction(TestAction::make('sendTest')->schemaComponent('email_body'))
            ->assertNotified('Test e-mail sent to me@example.test');

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) {
            $to = $event->message->getTo()[0]->getAddress();

            return $to === 'me@example.test' && str_starts_with($event->message->getSubject(), '[Test] 2 lines');
        });
        Event::assertDispatchedTimes(MessageSent::class, 1);
    }

    public function test_preview_shows_database_errors(): void
    {
        FakeExternalDatabaseDriver::$error = 'ORA-00942: table or view does not exist';

        Livewire::test(EditScheduledNotification::class, ['record' => $this->makeNotification($this->user)->id])
            ->mountAction(TestAction::make('previewData')->schemaComponent('query'))
            ->assertMountedActionModalSee('ORA-00942: table or view does not exist');
    }

    public function test_run_now_and_pause_from_the_edit_page(): void
    {
        Queue::fake();
        $notification = $this->makeNotification($this->user);

        Livewire::test(EditScheduledNotification::class, ['record' => $notification->id])
            ->callAction('runNow')
            ->callAction('toggleActive')
            ->assertFormSet(['is_active' => false]);

        Queue::assertPushed(RunScheduledNotificationJob::class, fn ($job) => $job->notificationId === $notification->id && $job->trigger === 'manual');
        $this->assertFalse($notification->refresh()->is_active);
        $this->assertNull($notification->next_run_at);
    }

    public function test_runs_and_emails_are_listed(): void
    {
        $this->app->resolving('mail.manager', fn ($manager) => $manager->extend('smtp', fn () => new NullTransport));
        FakeExternalDatabaseDriver::willReturn([['DOC_ID' => '7', 'EMAIL' => 'ann@example.test']]);
        $notification = $this->makeNotification($this->user);
        RunScheduledNotificationJob::dispatchSync($notification->id, 'manual');

        Livewire::test(RunsRelationManager::class, ['ownerRecord' => $notification, 'pageClass' => EditScheduledNotification::class])
            ->assertCanSeeTableRecords($notification->runs)
            ->assertSee('Completed');

        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $notification, 'pageClass' => EditScheduledNotification::class])
            ->assertCanSeeTableRecords($notification->emails)
            ->assertSee('Document 7');
    }
}
