<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\ViewAction;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use App\Jobs\SendQueuedEmailJob;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\EmailResource\Pages\ListEmails;
use App\Filament\Resources\EmailResource\Pages\EditEmail;
use AmidEsfahani\FilamentTinyEditor\TinyEditor; // <-- Add TinyEditor if editing body
use App\Filament\Resources\EmailResource\Pages;
use App\Models\Email;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth; // <-- Add Action for custom actions
// Add Job for sending single email if you create one
// use App\Jobs\SendSingleEmailJob;
use Filament\Notifications\Notification; // <-- Add Notification

class EmailResource extends Resource
{
    protected static ?string $model = Email::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-envelope'; // Use a different icon from batch

    protected static string | \UnitEnum | null $navigationGroup = 'Email Campaigns'; // Group with EmailBatch

    // Optional: Hide from main navigation if you only want to access via Relation Manager
    // protected static bool $shouldRegisterNavigation = false;

    // Scope queries to the logged-in user
    public static function getEloquentQuery(): Builder
    {
        // Ensure user relationship exists and is loaded correctly if needed for filtering
        // This assumes the Email model has a direct user_id or via batch
        return parent::getEloquentQuery()
            ->whereHas('email_batch', function ($query) {
                $query->where('user_id', Auth::id());
            });
        // Or if Email has user_id directly:
        // return parent::getEloquentQuery()->where('user_id', Auth::id());
    }


    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Email Details')
                    ->columns(2)
                    ->schema([
                        Select::make('email_batch_id')
                            ->relationship('email_batch', 'id', fn (Builder $query) => $query->where('user_id', Auth::id()))
                            ->label('Email Batch')
                            ->disabled()
                            ->required(),
                        TextInput::make('status')
                            ->disabled(),
                        TextInput::make('to_address')
                            ->label('To')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('cc_address')
                            ->label('CC')
                            ->maxLength(255),
                        TextInput::make('bcc_address')
                            ->label('BCC')
                            ->maxLength(255),
                        TextInput::make('subject')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TinyEditor::make('body')
                            ->required()
                            ->columnSpanFull(),
                        KeyValue::make('attachments') // Display attachments as KeyValue or custom component
                            ->label('Attachments (Paths)')
                            ->reorderable(false)
                            ->addable(false)
                            ->deletable(false)
                            ->editableKeys(false)
                            ->editableValues(false) // Make read-only for viewing
                            ->columnSpanFull(),
                        DateTimePicker::make('sent_at')
                            ->disabled(),
                        Textarea::make('error_message')
                            ->disabled()
                            ->columnSpanFull(),
                    ])
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('email_batch.id') // Or email_batch.subject if more descriptive
                    ->label('Batch ID')
                    ->numeric()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('to_address')
                    ->label('To')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subject')
                    ->limit(50) // Limit subject length for display
                    ->tooltip(fn (Email $record): string => $record->subject) // Show full subject on hover
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'primary' => 'pending',
                        'success' => 'sent',
                        'danger' => 'failed',
                    ])
                    ->searchable()
                    ->sortable(),
                 IconColumn::make('attachments')
                    ->label('Has Attachments')
                    ->boolean()
                    ->getStateUsing(fn (Email $record): bool => !empty($record->attachments)), // Check if attachments array is not empty
                TextColumn::make('sent_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                 SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'sent' => 'Sent',
                        'failed' => 'Failed',
                    ]),
                 SelectFilter::make('email_batch_id')
                    ->label('Email Batch')
                    ->relationship('email_batch', 'id', fn (Builder $query) => $query->where('user_id', Auth::id())),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    // Optionally restrict editing based on status
                    ->visible(fn (Email $record): bool => $record->status === 'pending' || $record->status === 'failed'),
                Action::make('send')
                    ->label('Send')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Send Email')
                    ->modalDescription('Are you sure you want to send this email now?')
                    ->visible(fn (Email $record): bool => $record->status === 'pending' || $record->status === 'failed') // Only show for pending/failed
                    ->action(function (Email $record) {
                        // Reuses the same job the batch sender uses.
                        SendQueuedEmailJob::dispatch($record->id);

                        Notification::make()
                            ->title('Email queued')
                            ->body("The email to {$record->to_address} has been queued for sending.")
                            ->success()
                            ->send();
                    }),

            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    // Add Bulk Send Action if needed
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            // Potentially add relation to the specific EmailBatch? Usually not needed here.
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmails::route('/'),
            // 'create' => Pages\CreateEmail::route('/create'), // Usually emails are created via batch
            //'view' => Pages\ViewEmail::route('/{record}'),
            'edit' => EditEmail::route('/{record}/edit'),
        ];
    }
}
