<?php

namespace App\Filament\Resources;

use AmidEsfahani\FilamentTinyEditor\TinyEditor;
use App\Filament\Resources\ScheduledNotificationResource\Pages\CreateScheduledNotification;
use App\Filament\Resources\ScheduledNotificationResource\Pages\EditScheduledNotification;
use App\Filament\Resources\ScheduledNotificationResource\Pages\ListScheduledNotifications;
use App\Filament\Resources\ScheduledNotificationResource\RelationManagers\EmailsRelationManager;
use App\Filament\Resources\ScheduledNotificationResource\RelationManagers\RunsRelationManager;
use App\Jobs\RunScheduledNotificationJob;
use App\Models\DatabaseConnection;
use App\Models\ScheduledNotification;
use App\Models\ScheduledNotificationRun;
use App\Models\SmtpConfiguration;
use App\Services\ExternalDatabase\QueryResult;
use App\Services\Mail\SmtpMailer;
use App\Services\Notifications\AiTemplateException;
use App\Services\Notifications\AiTemplateGenerator;
use App\Services\Notifications\EmailDraft;
use App\Services\Notifications\NotificationComposer;
use App\Services\Notifications\NotificationDataFetcher;
use App\Services\Notifications\ScheduleBuilder;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Scheduled notifications: a SELECT on an external database, an e-mail template
 * and a schedule. The create page walks through the same four parts as a wizard;
 * the edit page shows them as tabs.
 */
class ScheduledNotificationResource extends Resource
{
    protected static ?string $model = ScheduledNotification::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static string|\UnitEnum|null $navigationGroup = 'Automation';

    protected static ?string $navigationLabel = 'Scheduled Notifications';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('user_id', Auth::id());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make()
                ->columnSpanFull()
                ->persistTabInQueryString()
                ->tabs([
                    Tab::make('Data')->icon('heroicon-o-circle-stack')->schema(static::dataSchema()),
                    Tab::make('Recipients')->icon('heroicon-o-users')->schema(static::recipientsSchema()),
                    Tab::make('Message')->icon('heroicon-o-envelope')->schema(static::messageSchema()),
                    Tab::make('Schedule')->icon('heroicon-o-clock')->schema(static::scheduleSchema()),
                ]),
        ]);
    }

    /**
     * @return list<Step>
     */
    public static function wizardSteps(): array
    {
        return [
            Step::make('Data')
                ->description('Where the data comes from')
                ->icon('heroicon-o-circle-stack')
                ->schema(static::dataSchema())
                // Learn the query's columns, so the next steps can offer them.
                ->afterValidation(function (Get $get, Set $set) {
                    $preview = static::runPreview($get, null, 20);
                    if ($preview['result']) {
                        $set('columns', $preview['result']->columns);
                    } else {
                        Notification::make()
                            ->title('The query could not be run')
                            ->body($preview['error'].' You can continue and fix it later.')
                            ->warning()
                            ->send();
                    }
                }),
            Step::make('Recipients')
                ->description('Who gets which rows')
                ->icon('heroicon-o-users')
                ->schema(static::recipientsSchema()),
            Step::make('Message')
                ->description('What the e-mail says')
                ->icon('heroicon-o-envelope')
                ->schema(static::messageSchema()),
            Step::make('Schedule')
                ->description('When it runs')
                ->icon('heroicon-o-clock')
                ->schema(static::scheduleSchema()),
        ];
    }

    // ---------------------------------------------------------------------
    // Form parts
    // ---------------------------------------------------------------------

    public static function dataSchema(): array
    {
        return [
            Grid::make(2)->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('e.g. Pending approvals reminder'),
                Select::make('database_connection_id')
                    ->label('Database connection')
                    ->relationship('databaseConnection', 'name', fn (Builder $query) => $query->where('user_id', Auth::id()))
                    ->preload()
                    ->required()
                    ->live()
                    ->hintAction(
                        Action::make('newConnection')
                            ->label('Add a connection')
                            ->icon('heroicon-o-plus')
                            ->url(fn () => DatabaseConnectionResource::getUrl('create'))
                            ->openUrlInNewTab()
                    ),
            ]),
            Textarea::make('description')
                ->rows(2)
                ->maxLength(2000)
                ->placeholder('What this notification is for (optional)'),
            CodeEditor::make('query')
                ->label('SELECT query')
                ->language(Language::Sql)
                ->required()
                ->hintAction(static::previewDataAction())
                ->helperText(new HtmlString(
                    'One SELECT statement; each row returned is one record to notify about. '
                    .'Column names become placeholders, e.g. <code>[[ APPROVER_EMAIL ]]</code>. '
                    .'Use <code>:last_run_at</code> to get only rows created since the previous run, e.g. '
                    .'<code>WHERE created_at &gt; :last_run_at</code>; <code>:run_at</code> is the time of the current run.'
                )),
            Callout::make('Several records in one e-mail?')
                ->description(new HtmlString(
                    'For e-mails such as "your purchase orders with their lines", write <strong>one</strong> query that joins '
                    .'the header and line tables: one row per line, with the header columns repeated on each row. '
                    .'On the next step, combine the rows per recipient and group them by the header key (e.g. PO_NUMBER).'
                ))
                ->info(),
            Hidden::make('columns'),
        ];
    }

    public static function recipientsSchema(): array
    {
        return [
            Radio::make('send_mode')
                ->label('E-mails')
                ->options([
                    ScheduledNotification::MODE_PER_ROW => 'One e-mail per row',
                    ScheduledNotification::MODE_PER_RECIPIENT => 'One e-mail per recipient, with all of their rows',
                ])
                ->descriptions([
                    ScheduledNotification::MODE_PER_ROW => 'E.g. "Document 123 is waiting for your approval." for each document.',
                    ScheduledNotification::MODE_PER_RECIPIENT => 'E.g. "You have 3 documents waiting" with a list, or several purchase orders with their lines. Rows with the same To, CC and BCC go into the same e-mail.',
                ])
                ->default(ScheduledNotification::MODE_PER_ROW)
                ->required()
                ->live(),
            Grid::make(3)->schema([
                TextInput::make('email_to')
                    ->label('To')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('[[ APPROVER_EMAIL ]]')
                    ->datalist(fn (Get $get) => static::placeholderSuggestions($get))
                    ->helperText('A column such as [[ EMAIL ]], or fixed addresses separated by commas.'),
                TextInput::make('email_cc')
                    ->label('CC')
                    ->maxLength(255)
                    ->datalist(fn (Get $get) => static::placeholderSuggestions($get)),
                TextInput::make('email_bcc')
                    ->label('BCC')
                    ->maxLength(255)
                    ->datalist(fn (Get $get) => static::placeholderSuggestions($get)),
            ]),
            Grid::make(2)->schema([
                Select::make('group_by_column')
                    ->label('Group rows inside the e-mail by')
                    ->options(fn (Get $get) => static::columnOptions($get, 'group_by_column'))
                    ->placeholder('No grouping')
                    ->visible(fn (Get $get) => $get('send_mode') === ScheduledNotification::MODE_PER_RECIPIENT)
                    ->live()
                    ->helperText('Optional: one section per value, e.g. PO_NUMBER for one section per purchase order with its lines. '
                        .'Write the section between [[ GROUPS ]] and [[ ENDGROUPS ]] in the message.'),
                Select::make('unique_key_column')
                    ->label('Send each record only once, by')
                    ->options(fn (Get $get) => static::columnOptions($get, 'unique_key_column'))
                    ->placeholder('Send every row the query returns')
                    ->helperText('Optional: rows whose value in this column was already e-mailed are skipped in later runs (e.g. DOCUMENT_ID). '
                        .'Leave empty for reminders that repeat while the record is still in the query.'),
            ]),
            Text::make(fn (Get $get) => filled($get('columns'))
                ? ''
                : 'Tip: run the query preview on the Data step to list the columns here.')
                ->color('gray'),
        ];
    }

    public static function messageSchema(): array
    {
        return [
            Grid::make(2)->schema([
                Select::make('smtp_configuration_id')
                    ->label('Send with (SMTP configuration)')
                    ->relationship('smtpConfiguration', 'name', fn (Builder $query) => $query->where('user_id', Auth::id()))
                    ->preload()
                    ->required(),
                TextInput::make('email_subject')
                    ->label('Subject')
                    ->required()
                    ->maxLength(1000)
                    ->datalist(fn (Get $get) => static::placeholderSuggestions($get, withBuiltIns: true)),
            ]),
            TinyEditor::make('email_body')
                ->label('Message')
                ->setRelativeUrls(false)
                ->setConvertUrls(false)
                ->minHeight(420)
                // The editor starts inside a hidden wizard step / tab; TinyMCE's sticky
                // toolbar then miscalculates and covers the text area with no visible toolbar.
                ->toolbarSticky(false)
                ->required()
                ->hintActions([
                    static::generateTemplateAction(),
                    static::previewEmailAction(),
                    static::sendTestAction(),
                ])
                ->columnSpanFull(),
            Section::make('Template syntax')
                ->collapsible()
                ->collapsed()
                ->schema([
                    Text::make(fn (Get $get) => new HtmlString(view('filament.scheduled-notifications.template-help', [
                        'columns' => $get('columns') ?? [],
                    ])->render())),
                ]),
        ];
    }

    public static function scheduleSchema(): array
    {
        $showFor = fn (array $frequencies) => fn (Get $get) => in_array($get('schedule.frequency'), $frequencies, true);

        return [
            Grid::make(3)->schema([
                Select::make('schedule.frequency')
                    ->label('Runs')
                    ->options(ScheduleBuilder::FREQUENCIES)
                    ->default('daily')
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->rules([fn (Get $get) => static::scheduleRule($get)]),
                Select::make('schedule.every_minutes')
                    ->label('Every')
                    ->options(collect(ScheduleBuilder::MINUTE_INTERVALS)->mapWithKeys(fn ($m) => [$m => $m === 1 ? '1 minute' : "{$m} minutes"]))
                    ->default(15)
                    ->selectablePlaceholder(false)
                    ->visible($showFor(['minutes']))
                    ->live(),
                Select::make('schedule.every_hours')
                    ->label('Every')
                    ->options(collect(ScheduleBuilder::HOUR_INTERVALS)->mapWithKeys(fn ($h) => [$h => $h === 1 ? '1 hour' : "{$h} hours"]))
                    ->default(1)
                    ->selectablePlaceholder(false)
                    ->visible($showFor(['hourly']))
                    ->live(),
                TextInput::make('schedule.at_minute')
                    ->label('At minute')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(59)
                    ->default(0)
                    ->prefix(':')
                    ->visible($showFor(['hourly']))
                    ->live(onBlur: true),
                TimePicker::make('schedule.time')
                    ->label('At')
                    ->seconds(false)
                    ->default('08:00')
                    ->required($showFor(['daily', 'weekly', 'monthly']))
                    ->visible($showFor(['daily', 'weekly', 'monthly']))
                    ->live(),
                Select::make('schedule.day_of_month')
                    ->label('On day')
                    ->options(collect(range(1, 28))->mapWithKeys(fn ($d) => [$d => (string) $d])->put('L', 'Last day of the month'))
                    ->default(1)
                    ->selectablePlaceholder(false)
                    ->visible($showFor(['monthly']))
                    ->live(),
                TextInput::make('schedule.expression')
                    ->label('Cron expression')
                    ->placeholder('*/10 7-19 * * 1-5')
                    ->required($showFor(['cron']))
                    ->visible($showFor(['cron']))
                    ->helperText('minute hour day-of-month month day-of-week')
                    ->live(onBlur: true),
            ]),
            CheckboxList::make('schedule.days')
                ->label('On')
                ->options(ScheduleBuilder::DAYS)
                ->default([1, 2, 3, 4, 5])
                ->columns(7)
                ->required($showFor(['weekly']))
                ->visible($showFor(['weekly']))
                ->live(),
            Grid::make(3)
                ->visible($showFor(['minutes', 'hourly']))
                ->schema([
                    Select::make('schedule.from_hour')
                        ->label('Only from')
                        ->options(collect(range(0, 23))->mapWithKeys(fn ($h) => [$h => sprintf('%02d:00', $h)]))
                        ->placeholder('Any time')
                        ->live(),
                    Select::make('schedule.until_hour')
                        ->label('Until')
                        ->options(collect(range(1, 24))->mapWithKeys(fn ($h) => [$h => sprintf('%02d:00', $h)]))
                        ->placeholder('Any time')
                        ->requiredWith('schedule.from_hour')
                        ->live(),
                ]),
            Toggle::make('schedule.weekdays_only')
                ->label('Only on weekdays (Mon-Fri)')
                ->visible($showFor(['minutes', 'hourly', 'daily']))
                ->live(),
            Grid::make(2)->schema([
                Select::make('timezone')
                    ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                    ->default(fn () => config('app.timezone'))
                    ->searchable()
                    ->required()
                    ->live()
                    ->helperText('Schedule times, :last_run_at and :run_at use this timezone.'),
                Toggle::make('is_active')
                    ->label('Active')
                    ->helperText('Runs on schedule only while active. Preview and send yourself a test first.')
                    ->default(false)
                    ->inline(false),
            ]),
            Text::make(fn (Get $get) => static::scheduleSummary($get)),
        ];
    }

    // ---------------------------------------------------------------------
    // Form actions
    // ---------------------------------------------------------------------

    public static function previewDataAction(): Action
    {
        return Action::make('previewData')
            ->label('Run & preview')
            ->icon('heroicon-o-play')
            ->modalHeading('Query preview')
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(function (Get $get, Set $set, ?ScheduledNotification $record) {
                $preview = static::runPreview($get, $record, 20);
                if ($preview['result']) {
                    $set('columns', $preview['result']->columns);
                }

                return view('filament.scheduled-notifications.data-preview', $preview);
            });
    }

    public static function generateTemplateAction(): Action
    {
        $sampleRows = max(0, (int) config('massmess.scheduled_notifications.ai_sample_rows', 20));

        return Action::make('generateTemplate')
            ->label('Generate with AI')
            ->icon('heroicon-o-sparkles')
            ->modalHeading('Write the message with AI')
            ->modalDescription('Gemini writes the subject and message from your instructions and the query results, replacing the current ones. Check the result with "Preview e-mails" before activating.')
            ->modalSubmitActionLabel('Generate')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                Textarea::make('instructions')
                    ->label('What should the e-mail say?')
                    ->placeholder("Examples:\n- A short reminder that the document is waiting for approval.\n- A summary of all purchase orders waiting for approval: one block per PO with vendor, date and total, then a table of its lines.\n- In Azerbaijani, formal tone.")
                    ->rows(5)
                    ->required()
                    ->maxLength(4000),
                Toggle::make('include_data')
                    ->label('Send sample rows to Gemini')
                    ->helperText($sampleRows > 0
                        ? "Up to {$sampleRows} rows of the query results are sent to Google so the AI understands the data. Turn off to send column names only."
                        : 'Only column names are sent (NOTIFICATIONS_AI_SAMPLE_ROWS is 0).')
                    ->default($sampleRows > 0)
                    ->disabled($sampleRows === 0),
                Toggle::make('revise')
                    ->label('Revise the current message instead of starting over')
                    ->helperText('The current subject and message are sent along with your instructions.')
                    ->default(false),
            ])
            ->action(function (array $data, Get $get, Set $set, ?ScheduledNotification $record) {
                $fail = fn (string $title, string $body) => Notification::make()->title($title)->body($body)->danger()->send();

                if (! AiTemplateGenerator::isConfigured()) {
                    $fail('AI generation is not set up', 'Add GEMINI_API_KEY to the .env file.');

                    return;
                }

                // Each generation is a paid API call: limit how often one user can trigger it.
                $limiterKey = 'ai-template:'.Auth::id();
                if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
                    $fail('Too many requests', 'Try again in '.RateLimiter::availableIn($limiterKey).' seconds.');

                    return;
                }
                RateLimiter::hit($limiterKey, 60);

                $preview = static::runPreview($get, $record);
                $columns = $preview['result']?->columns ?? ($get('columns') ?? []);

                if ($columns === []) {
                    $fail('No columns known yet', trim(($preview['error'] ?? '').' Run the query preview on the Data step first.'));

                    return;
                }

                $set('columns', $columns);

                // Columns used for the addresses are not repeated in the message.
                preg_match_all('/\[\[\s*([A-Za-z0-9_]+)\s*\]\]/', $get('email_to').' '.$get('email_cc').' '.$get('email_bcc'), $m);

                try {
                    $template = app(AiTemplateGenerator::class)->generate(
                        (string) $data['instructions'],
                        $columns,
                        ($data['include_data'] ?? false) ? ($preview['result']?->rows ?? []) : [],
                        (string) $get('send_mode'),
                        $get('send_mode') === ScheduledNotification::MODE_PER_RECIPIENT ? $get('group_by_column') : null,
                        array_values(array_unique($m[1])),
                        ($data['revise'] ?? false) ? ['subject' => $get('email_subject'), 'body' => $get('email_body')] : null,
                    );
                } catch (AiTemplateException $e) {
                    $fail('The message was not generated', $e->getMessage());

                    return;
                }

                $set('email_subject', $template['subject']);
                $set('email_body', $template['body']);

                $notification = Notification::make()
                    ->title('Message generated')
                    ->body($template['warnings'] === []
                        ? 'Check it with "Preview e-mails" and adjust the wording if needed.'
                        : implode(' ', $template['warnings']).' Check it with "Preview e-mails".');

                ($template['warnings'] === [] ? $notification->success() : $notification->warning())->send();
            });
    }

    public static function previewEmailAction(): Action
    {
        return Action::make('previewEmail')
            ->label('Preview e-mails')
            ->icon('heroicon-o-eye')
            ->modalHeading('E-mail preview')
            ->modalDescription('Made from the current query results. Nothing is sent.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(function (Get $get, ?ScheduledNotification $record) {
                return view('filament.scheduled-notifications.email-preview', static::composePreview($get, $record));
            });
    }

    public static function sendTestAction(): Action
    {
        return Action::make('sendTest')
            ->label('Send me a test')
            ->icon('heroicon-o-paper-airplane')
            ->requiresConfirmation()
            ->modalHeading('Send a test e-mail')
            ->modalDescription(fn () => 'Sends the first e-mail of the preview to '.Auth::user()?->email.' only, not to its recipients.')
            ->modalSubmitActionLabel('Send test')
            ->action(function (Get $get, ?ScheduledNotification $record) {
                $preview = static::composePreview($get, $record);
                $smtp = SmtpConfiguration::where('user_id', Auth::id())->find($get('smtp_configuration_id'));

                $problem = match (true) {
                    $preview['error'] !== null => $preview['error'],
                    $preview['drafts'] === [] => 'The query returned no rows, so there is nothing to send.',
                    $smtp === null => 'Choose an SMTP configuration first.',
                    default => null,
                };

                if ($problem) {
                    Notification::make()->title('Test not sent')->body($problem)->danger()->send();

                    return;
                }

                /** @var EmailDraft $draft */
                $draft = $preview['drafts'][0];
                $note = '<p style="background:#fef3c7;padding:8px;border:1px solid #f59e0b;font-family:sans-serif;font-size:12px;">'
                    .'Test e-mail. It would go to: '.e($draft->to)
                    .($draft->cc ? ' &middot; CC: '.e($draft->cc) : '')
                    .($draft->bcc ? ' &middot; BCC: '.e($draft->bcc) : '').'</p>';

                try {
                    app(SmtpMailer::class)->send($smtp, (string) Auth::user()->email, null, null, '[Test] '.$draft->subject, $note.$draft->body);
                } catch (Throwable $e) {
                    Notification::make()->title('Sending failed')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()->title('Test e-mail sent to '.Auth::user()->email)->success()->send();
            });
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * An unsaved notification built from the form's current values, for previews.
     */
    public static function notificationFromState(Get $get, ?ScheduledNotification $record = null): ScheduledNotification
    {
        $notification = new ScheduledNotification;
        $notification->forceFill([
            'user_id' => Auth::id(),
            'query' => (string) $get('query'),
            'send_mode' => $get('send_mode') ?: ScheduledNotification::MODE_PER_ROW,
            'group_by_column' => $get('group_by_column') ?: null,
            'unique_key_column' => $get('unique_key_column') ?: null,
            'email_to' => (string) $get('email_to'),
            'email_cc' => $get('email_cc'),
            'email_bcc' => $get('email_bcc'),
            'email_subject' => (string) $get('email_subject'),
            'email_body' => (string) $get('email_body'),
            'schedule' => $get('schedule') ?? [],
            'timezone' => $get('timezone') ?: config('app.timezone'),
            // Keep the real query window when editing a notification that already ran.
            'last_success_at' => $record?->last_success_at,
        ]);

        try {
            $notification->cron_expression = app(ScheduleBuilder::class)->toCron($notification->schedule);
        } catch (Throwable) {
            $notification->cron_expression = null;
        }

        $notification->setRelation(
            'databaseConnection',
            DatabaseConnection::where('user_id', Auth::id())->find($get('database_connection_id'))
        );

        return $notification;
    }

    /**
     * Runs the query from the form with a row limit.
     *
     * @return array{result: ?QueryResult, error: ?string, windowStart: ?CarbonImmutable, timezone: string}
     */
    public static function runPreview(Get $get, ?ScheduledNotification $record = null, ?int $limit = null): array
    {
        $notification = static::notificationFromState($get, $record);
        $limit ??= max(1, (int) config('massmess.scheduled_notifications.preview_rows', 200));

        try {
            [$result, $windowStart] = app(NotificationDataFetcher::class)->fetch($notification, now(), $limit);

            return ['result' => $result, 'error' => null, 'windowStart' => $windowStart, 'timezone' => $notification->timezone];
        } catch (Throwable $e) {
            return ['result' => null, 'error' => $e->getMessage(), 'windowStart' => null, 'timezone' => $notification->timezone];
        }
    }

    /**
     * The e-mails the current form values would produce from the preview rows.
     * The "send only once" filter is not applied: previews show everything.
     *
     * @return array{drafts: list<EmailDraft>, error: ?string, rowCount: int, truncated: bool, windowStart: ?CarbonImmutable, timezone: string}
     */
    public static function composePreview(Get $get, ?ScheduledNotification $record = null): array
    {
        $preview = static::runPreview($get, $record);
        $drafts = [];

        if ($preview['result']) {
            $notification = static::notificationFromState($get, $record);

            try {
                $drafts = app(NotificationComposer::class)->compose($notification, $preview['result']->rows, $preview['result']->columns, [
                    '_run_date' => now()->setTimezone($notification->timezone)->format('Y-m-d H:i'),
                ]);
            } catch (Throwable $e) {
                $preview['error'] = $e->getMessage();
            }
        }

        return [
            'drafts' => $drafts,
            'error' => $preview['error'],
            'rowCount' => count($preview['result']?->rows ?? []),
            'truncated' => (bool) $preview['result']?->truncated,
            'windowStart' => $preview['windowStart'],
            'timezone' => $preview['timezone'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function columnOptions(Get $get, string $field): array
    {
        $columns = $get('columns') ?? [];
        if (filled($get($field)) && ! in_array($get($field), $columns, true)) {
            $columns[] = $get($field);
        }

        return array_combine($columns, $columns) ?: [];
    }

    /**
     * @return list<string>
     */
    private static function placeholderSuggestions(Get $get, bool $withBuiltIns = false): array
    {
        $suggestions = array_map(fn ($c) => "[[ {$c} ]]", $get('columns') ?? []);

        return $withBuiltIns ? [...$suggestions, '[[ _row_count ]]', '[[ _group_count ]]', '[[ _run_date ]]'] : $suggestions;
    }

    private static function scheduleRule(Get $get): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get) {
            try {
                app(ScheduleBuilder::class)->toCron($get('schedule') ?? []);
            } catch (Throwable $e) {
                $fail($e->getMessage());
            }
        };
    }

    private static function scheduleSummary(Get $get): HtmlString
    {
        $builder = app(ScheduleBuilder::class);
        $schedule = $get('schedule') ?? [];
        $timezone = $get('timezone') ?: config('app.timezone');

        try {
            $cron = $builder->toCron($schedule);
            $dates = $builder->nextRunDates($cron, $timezone, 5);
        } catch (Throwable $e) {
            return new HtmlString('<span style="color:#dc2626;">'.e($e->getMessage()).'</span>');
        }

        $items = collect($dates)
            ->map(fn (CarbonImmutable $d) => '<li>'.e($d->setTimezone($timezone)->format('D, Y-m-d H:i')).'</li>')
            ->implode('');

        return new HtmlString('<div class="text-sm"><strong>'.e($builder->describe($schedule)).'</strong> ('.e($timezone).')'
            .'<div style="margin-top:4px;color:#6b7280;">Next runs:</div><ul style="list-style:disc;margin-left:1.25rem;">'.$items.'</ul></div>');
    }

    // ---------------------------------------------------------------------
    // Table
    // ---------------------------------------------------------------------

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (ScheduledNotification $record) => $record->databaseConnection?->name),
                TextColumn::make('schedule')
                    ->label('Schedule')
                    ->state(fn (ScheduledNotification $record) => app(ScheduleBuilder::class)->describe($record->schedule ?? [])),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('next_run_at')
                    ->label('Next run')
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('last_status')
                    ->label('Last run')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => ScheduledNotificationRun::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (?string $state) => ScheduledNotificationRun::STATUS_COLORS[$state] ?? 'gray')
                    ->description(fn (ScheduledNotification $record) => $record->last_run_at?->diffForHumans())
                    ->placeholder('Never run'),
                TextColumn::make('latestRun.sent_count')
                    ->label('Last sent')
                    ->numeric()
                    ->placeholder('-'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    static::runNowAction(),
                    static::toggleActiveAction(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['databaseConnection', 'latestRun']))
            ->poll('30s');
    }

    public static function runNowAction(): Action
    {
        return Action::make('runNow')
            ->label('Run now')
            ->icon('heroicon-o-play')
            ->color('primary')
            ->requiresConfirmation()
            ->modalDescription('Runs the query now and sends the e-mails to their real recipients, whether or not the notification is active.')
            ->action(function (ScheduledNotification $record) {
                RunScheduledNotificationJob::dispatch($record->id, 'manual');

                Notification::make()
                    ->title('Run started')
                    ->body('Follow its progress under Runs.')
                    ->success()
                    ->send();
            });
    }

    public static function toggleActiveAction(): Action
    {
        return Action::make('toggleActive')
            ->label(fn (ScheduledNotification $record) => $record->is_active ? 'Pause' : 'Activate')
            ->icon(fn (ScheduledNotification $record) => $record->is_active ? 'heroicon-o-pause' : 'heroicon-o-bolt')
            ->color(fn (ScheduledNotification $record) => $record->is_active ? 'warning' : 'success')
            ->requiresConfirmation(fn (ScheduledNotification $record) => ! $record->is_active)
            ->modalDescription('From now on, e-mails are sent to the real recipients on schedule.')
            ->action(function (ScheduledNotification $record) {
                $record->is_active = ! $record->is_active;
                if ($record->is_active) {
                    $record->consecutive_failures = 0;
                }
                $record->save();

                Notification::make()
                    ->title($record->is_active ? 'Activated: next run '.$record->next_run_at?->diffForHumans() : 'Paused')
                    ->success()
                    ->send();
            });
    }

    public static function getRelations(): array
    {
        return [
            RunsRelationManager::class,
            EmailsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListScheduledNotifications::route('/'),
            'create' => CreateScheduledNotification::route('/create'),
            'edit' => EditScheduledNotification::route('/{record}/edit'),
        ];
    }
}
