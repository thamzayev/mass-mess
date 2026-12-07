<?php

namespace App\Filament\Resources\ScheduledNotificationResource\RelationManagers;

use App\Jobs\SendQueuedEmailJob;
use App\Models\Email;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class EmailsRelationManager extends RelationManager
{
    protected static string $relationship = 'emails';

    protected static ?string $title = 'E-mails';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('emails.id', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('created_at')->label('Created')->dateTime()->sortable(),
                TextColumn::make('to_address')->label('To')->searchable()->limit(40),
                TextColumn::make('subject')->searchable()->limit(60),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'sent' => 'success',
                        'failed' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('sent_at')->dateTime()->placeholder('-'),
                TextColumn::make('error_message')
                    ->label('Error')
                    ->limit(60)
                    ->tooltip(fn (Email $record) => $record->error_message)
                    ->color('danger'),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'pending' => 'Pending',
                    'sent' => 'Sent',
                    'failed' => 'Failed',
                ]),
            ])
            ->recordActions([
                Action::make('show')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (Email $record) => $record->subject)
                    ->modalWidth(Width::FourExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (Email $record) => view('filament.scheduled-notifications.email-view', ['email' => $record])),
                Action::make('resend')
                    ->label('Resend')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (Email $record) => $record->status === 'failed' && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->action(function (Email $record) {
                        $record->update(['status' => 'pending', 'error_message' => null]);
                        SendQueuedEmailJob::dispatch($record->id);

                        Notification::make()->title('E-mail queued')->success()->send();
                    }),
            ]);
    }
}
