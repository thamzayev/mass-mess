<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Utilities\Get;
use Exception;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\EmailBatchResource\RelationManagers\EmailsRelationManager;
use App\Filament\Resources\EmailBatchResource\Pages\ListEmailBatches;
use App\Filament\Resources\EmailBatchResource\Pages\CreateEmailBatch;
use App\Filament\Resources\EmailBatchResource\Pages\ViewEmailBatch;
use App\Filament\Resources\EmailBatchResource\Pages\EditEmailBatch;
use AmidEsfahani\FilamentTinyEditor\TinyEditor;
use App\Filament\Resources\EmailBatchResource\Pages;
use App\Filament\Resources\EmailBatchResource\RelationManagers;
use App\Jobs\GenerateBatchEmailsJob;
use App\Models\EmailBatch;
use App\Services\CsvProcessingService;
use Filament\Forms;
use App\Jobs\SendGeneratedEmailsJob;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

class EmailBatchResource extends Resource
{
    protected static ?string $model = EmailBatch::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-envelope-open';

    // Scope queries to the logged-in user
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('user_id', Auth::id());
    }

    /**
     * Fills data_headers, data_rows and total_recipients from the uploaded CSV
     * file on the server, so recipient data never round-trips through the browser.
     */
    public static function withCsvData(array $data): array
    {
        $path = $data['csv_file_path'] ?? null;
        if (is_array($path)) {
            $path = array_values($path)[0] ?? null;
        }

        if (! is_string($path) || $path === '' || ! Storage::disk('private')->exists($path)) {
            return $data;
        }

        $csv = app(CsvProcessingService::class)->parse($path, 'private');

        $data['data_headers'] = $csv['headers'];
        $data['data_rows'] = $csv['rows'];
        $data['total_recipients'] = $csv['total'];

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Section::make('Upload CSV File')
                        ->schema([
                            TextInput::make('name')
                                ->label('Batch Name')
                                ->placeholder('Enter a name for this batch')
                                ->required()
                                ->columnSpanFull(),
                            FileUpload::make('csv_file_path')
                                ->label('Upload Recipient CSV File')
                                ->required()
                                ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                                ->maxSize(fn (): int => (int) config('massmess.uploads.csv_max_kb'))
                                ->disk('private')
                                ->directory(fn (): string => 'csv-uploads/'.Auth::id())
                                ->visibility('private')
                                ->storeFiles(true)
                                ->live()
                                // Preview only: the stored rows are re-read from the saved file
                                // on the server when the batch is saved (see the Create/Edit pages).
                                ->afterStateUpdated(function ($state, Set $set) {
                                    $file = is_array($state) ? (array_values($state)[0] ?? null) : $state;

                                    if (! $file instanceof TemporaryUploadedFile) {
                                        $set('csv_headers_available', false);

                                        return;
                                    }

                                    try {
                                        $csv = app(CsvProcessingService::class)->parse($file->getRealPath(), null);
                                        $set('csv_headers_available', true);
                                        $set('data_headers', $csv['headers']);
                                        $set('total_recipients', $csv['total']);
                                        $set('csv_preview_data', array_slice($csv['rows'], 0, 5)); // Preview first 5 rows
                                    } catch (Exception $e) {
                                        Log::error('Error processing CSV file: '.$e->getMessage());
                                        $set('csv_headers_available', false); // Indicate failure
                                    }
                                })
                                ->columnSpanFull(),
                            TextInput::make('total_recipients')
                                ->label('Total Recipients')
                                ->disabled()
                                ->dehydrated()
                                ->visible(fn(Get $get) => $get('csv_headers_available'))
                                ->columnSpanFull(),
                            Placeholder::make('csv_preview')
                                ->label('Data Preview (First 5 Rows)')
                                ->content(function (Get $get): HtmlString {
                                    $headers = $get('data_headers');
                                    $previewData = $get('csv_preview_data');

                                    if (empty($headers) || empty($previewData)) {
                                        return new HtmlString('<p>Upload a CSV file to see a preview.</p>');
                                    }

                                    // Build HTML Table
                                    $tableHtml = '<div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">';
                                    $tableHtml .= '<table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">';
                                    $tableHtml .= '<thead class="bg-gray-50 dark:bg-gray-800">';
                                    $tableHtml .= '<tr>';
                                    foreach ($headers as $header) {
                                        $tableHtml .= '<th scope="col" class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 tracking-wider">' . htmlspecialchars($header) . '</th>';
                                    }
                                    $tableHtml .= '</tr>';
                                    $tableHtml .= '</thead>';
                                    $tableHtml .= '<tbody class="bg-white dark:bg-gray-900 divide-y divide-gray-200 dark:divide-gray-700">';
                                    foreach ($previewData as $row) {
                                        $tableHtml .= '<tr>';
                                        // Ensure row iteration matches header order
                                        foreach ($headers as $headerKey) {
                                            $value = $row[$headerKey] ?? ''; // Get value by header key
                                            $tableHtml .= '<td class="px-3 py-2 whitespace-nowrap text-gray-700 dark:text-gray-200">' . htmlspecialchars($value) . '</td>';
                                        }
                                        $tableHtml .= '</tr>';
                                    }
                                    $tableHtml .= '</tbody>';
                                    $tableHtml .= '</table>';
                                    $tableHtml .= '</div>';


                                    return new HtmlString($tableHtml);
                                })
                                ->visible(fn(Get $get) => $get('csv_headers_available'))
                                ->columnSpanFull(),
                        ]),
                    Section::make('Email Configuration')
                        ->description('Configure the email settings and content.')
                        ->schema([
                            Section::make()
                                ->schema([
                                    Section::make('Email Content')
                                        ->description('Customize the email content and attachments.')
                                        ->schema([
                                            TextInput::make('email_to')
                                                ->label('Recipient Email Address')
                                                ->placeholder('Enter the email address to send to.')
                                                ->required()
                                                ->columnSpanFull(),
                                            TextInput::make('email_cc')
                                                ->label('CC Email Address')
                                                ->placeholder('Enter CC email addresses, separated by commas.')
                                                ->columnSpanFull(),
                                            TextInput::make('email_bcc')
                                                ->label('BCC Email Address')
                                                ->placeholder('Enter BCC email addresses, separated by commas.')
                                                ->columnSpanFull(),
                                            TextInput::make('email_subject')
                                                ->label('Email Subject')
                                                ->hint('Use [[ column_name ]] for dynamic content.') // Adjust hint based on syntax
                                                ->required()
                                                ->columnSpanFull(),
                                            TinyEditor::make('email_body')
                                                ->setRelativeUrls(false)
                                                ->setConvertUrls(false)
                                                ->label('Email Body')
                                                ->hint('Use [[ column_name ]] for dynamic content.') // Adjust hint
                                                ->required()
                                                ->columnSpanFull(),
                                        ])
                                        ->extraAttributes([
                                            'style' => 'background-color:#e9eaeb',
                                        ]),
                                    Section::make('Attachments')
                                        ->description('Add static or personalized attachments.')
                                        ->schema([
                                            FileUpload::make('attachment_paths')
                                                ->label('Static Attachments')
                                                ->multiple()
                                                ->acceptedFileTypes(['application/pdf', 'image/*'])
                                                ->maxSize(fn (): int => (int) config('massmess.uploads.attachment_max_kb'))
                                                // Original file names are kept (they become the attachment
                                                // names), so each upload gets its own folder to avoid
                                                // overwriting files of other batches or users.
                                                ->preserveFilenames()
                                                ->storeFiles()
                                                ->disk('private')
                                                ->directory(fn (): string => 'static-attachments/'.Auth::id().'/'.Str::ulid())
                                                ->visibility('private')
                                                ->columnSpanFull(),
                                            Repeater::make('personalizedAttachments')
                                                ->relationship('personalizedAttachments')
                                                ->label('Personalized Attachments')
                                                ->schema([
                                                    TextInput::make('filename')
                                                        ->label('Attachment Filename')
                                                        ->placeholder('Enter the anticipted filename for the attachment.')
                                                        ->hint('Use [[ column_name ]] for dynamic content.')
                                                        ->required(),
                                                    TinyEditor::make('header')
                                                        ->label('Attachment Header')
                                                        ->hint('Use [[ column_name ]] for dynamic content.')
                                                        ->setRelativeUrls(false)
                                                        ->setConvertUrls(false),
                                                    TinyEditor::make('template')
                                                        ->label('Attachment Template (PDF)')
                                                        ->hint('Use [[ column_name ]] for dynamic content.')
                                                        ->required()
                                                        ->setRelativeUrls(false)
                                                        ->setConvertUrls(false),
                                                    TinyEditor::make('footer')
                                                        ->label('Attachment Footer')
                                                        ->hint('Use [[ column_name ]], {{PAGE}} and {{PAGES}} for dynamic content.')
                                                        ->setRelativeUrls(false)
                                                        ->setConvertUrls(false),

                                                ])
                                                ->required(fn(Get $get): bool => $get('has_personalized_attachments')) // Require if toggle is on
                                                ->visible(fn(Get $get): bool => $get('has_personalized_attachments')) // Show if toggle is on
                                                ->collapsible()
                                                ->cloneable()
                                                ->columnSpanFull(),
                                        ])
                                        ->extraAttributes([
                                            'style' => 'background-color:#e9eaeb',
                                        ]),
                                ])->columnSpan(3),



                            Section::make('Additional Settings')
                                ->description('Configure additional settings for the email batch.')
                                ->schema([
                                    TagsInput::make('data_headers')
                                        ->label('Available CSV Headers')
                                        ->placeholder('Headers found in the uploaded CSV file are below.')
                                        ->visible(fn(Get $get) => $get('csv_headers_available'))
                                        ->disabled()
                                        ->dehydrated(true)
                                        ->tagPrefix('[[')
                                        ->tagSuffix(']]')
                                        ->hint('Use these headers in your email templates.'),
                                    Toggle::make('has_personalized_attachments')
                                        ->label('Enable Personalized Attachment?')
                                        ->live(),
                                    Toggle::make('tracking_enabled')
                                        ->label('Enable Email Open/Click Tracking?')
                                        ->default(false),
                                ])
                                ->columnSpan(1),

                        ])->columns(4),
                    Section::make('Email Connection Configuration')
                        ->description('Select the SMTP configuration to use for sending emails.')
                        ->schema([
                            Select::make('smtp_configuration_id')
                                ->label('Select SMTP Configuration')
                                ->relationship(
                                    name: 'smtpConfiguration',
                                    titleAttribute: 'name',
                                    modifyQueryUsing: fn(Builder $query) => $query->where('user_id', Auth::id()) // Filter by user
                                )
                                ->searchable()
                                ->preload()
                                ->required(),
                        ]),
                ])->columnSpanFull()
                ->extraAttributes(['style' => 'background-color:#ccc'])
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Batch Name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('smtpConfiguration.name')
                    ->label('SMTP Config')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'gray' => 'draft',
                        'warning' => fn($state): bool => in_array($state, ['generating', 'sending']),
                        'success' => 'sent',
                        'danger' => 'failed',
                    ])
                    ->searchable(),
                TextColumn::make('total_recipients')
                    ->numeric(),
                TextColumn::make('generated_count')
                    ->numeric(),
                TextColumn::make('sent_count')
                    ->numeric(),
                TextColumn::make('failed_count')
                    ->numeric(),
                IconColumn::make('tracking_enabled')
                    ->label('Tracking')
                    ->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'generating' => 'Generating',
                        'sending' => 'Sending',
                        'sent' => 'Sent',
                        'failed' => 'Failed',
                    ]),
                SelectFilter::make('smtp_configuration_id')
                    ->label('SMTP Config')
                    ->relationship('smtpConfiguration', 'name', fn(Builder $query) => $query->where('user_id', Auth::id())),

            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    Action::make('clone')
                        ->label('Clone (Coming Soon)')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('info')
                        ->url(fn (EmailBatch $record): string => static::getUrl('create', ['clone_from' => $record->id])),
                    Action::make('generate')
                        ->label('Generate')
                        ->icon('heroicon-o-play-circle') // Or 'heroicon-o-arrow-path' for retry
                        ->color('primary')
                        ->requiresConfirmation()
                        ->modalHeading('Generate Emails')
                        ->modalDescription('Start generating emails for this batch?')
                        ->action(function (EmailBatch $record) {
                            // Double-check status
                            if (!in_array($record->status, ['draft', 'failed'])) {
                                 Notification::make()
                                    ->title('Cannot Generate')
                                    ->body('Emails can only be generated for batches in draft or failed status.')
                                    ->warning()
                                    ->send();
                                return;
                            }

                            $record->update(['status' => 'generating', 'generated_count' => 0, 'failed_count' => 0]); // Reset counts
                            GenerateBatchEmailsJob::dispatch($record);

                            Notification::make()
                                ->title('Batch Generation Started')
                                ->body('The batch generation process has started for batch ID: ' . $record->id)
                                ->success()
                                ->send();
                        })
                        ->visible(fn (EmailBatch $record): bool => in_array($record->status, ['draft', 'failed'])), // Show only for draft or failed

                    // Add the Send Emails Action
                    Action::make('sendEmails')
                        ->label('Send Emails')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Send Batch Emails')
                        ->modalDescription('Are you sure you want to start sending emails for this batch?')
                        ->action(function (EmailBatch $record) {
                            // Check if the batch is ready to be sent
                            if ($record->status !== 'generated') {
                                Notification::make()
                                    ->title('Cannot Send')
                                    ->body('Emails can only be sent for batches with status "generated".')
                                    ->warning()
                                    ->send();
                                return;
                            }

                            // Update status and dispatch the sending job
                            $record->update(['status' => 'sending']); // Or 'queued_sending'
                            SendGeneratedEmailsJob::dispatch($record->id); // Dispatch the job to handle sending

                            Notification::make()->success()->title('Sending Started')->body('The email sending process has been initiated for batch ID: ' . $record->id)->send();
                        })
                        ->visible(fn (EmailBatch $record): bool => $record->status === 'generated'), // Only show if emails are generated

                    Action::make('resetToDraft')
                        ->label('Reset to Draft')
                        ->icon('heroicon-o-arrow-path')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Reset Batch to Draft')
                        ->modalDescription('Are you sure you want to reset this batch to draft? All generated emails for this batch will be permanently deleted, and its progress (generated, sent, failed counts) will be reset. This action cannot be undone.')
                        ->action(function (EmailBatch $record) {
                            try {
                                DB::transaction(function () use ($record) {
                                    // Delete associated emails - Assuming 'Emails' is the correct relationship name
                                    $record->Emails()->delete();

                                    // Update batch status and reset counts
                                    $record->update([
                                        'status' => 'draft',
                                        'generated_count' => 0,
                                        'sent_count' => 0,
                                        'failed_count' => 0,
                                    ]);
                                });

                                Notification::make()
                                    ->title('Batch Reset Successfully')
                                    ->body("Email Batch ID {$record->id} has been reset to draft. All associated emails have been deleted.")
                                    ->success()
                                    ->send();
                            } catch (Exception $e) {
                                Log::error("Error resetting EmailBatch ID {$record->id} to draft: " . $e->getMessage(), ['exception' => $e]);
                                Notification::make()->danger()->title('Reset Failed')->body('An unexpected error occurred: ' . $e->getMessage())->send();
                            }
                        })
                        ->visible(fn (EmailBatch $record): bool => in_array($record->status, ['generating', 'generated', 'sending', 'failed'])),
                        DeleteAction::make()
                            ->requiresConfirmation()
                            ->modalHeading('Delete Email Batch')
                            ->modalDescription('Are you sure you want to delete this email batch? This action cannot be undone.')
                            ->action(function (EmailBatch $record) {
                                $record->delete();
                                Notification::make()->success()->title('Batch Deleted')->body('The email batch has been deleted successfully.')->send();
                            }),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    // Add bulk actions like retry failed maybe?
                ]),
            ])
            ->defaultSort('created_at', 'desc'); // Sort by newest first
    }

    public static function getRelations(): array
    {
        return [
            EmailsRelationManager::class,
            //RelationManagers\EmailTrackingEventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailBatches::route('/'),
            'create' => CreateEmailBatch::route('/create'),
            'view' => ViewEmailBatch::route('/{record}'),
            'edit' => EditEmailBatch::route('/{record}/edit'),
        ];
    }
}
