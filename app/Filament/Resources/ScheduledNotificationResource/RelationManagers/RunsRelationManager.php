<?php

namespace App\Filament\Resources\ScheduledNotificationResource\RelationManagers;

use App\Models\ScheduledNotificationRun;
use Carbon\CarbonInterface;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class RunsRelationManager extends RelationManager
{
    protected static string $relationship = 'runs';

    protected static ?string $title = 'Runs';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('started_at')
                    ->label('Started')
                    ->dateTime()
                    ->description(fn (ScheduledNotificationRun $record) => $record->trigger === 'manual' ? 'Run by hand' : null),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ScheduledNotificationRun::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => ScheduledNotificationRun::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('rows_fetched')->label('Rows')->numeric(),
                TextColumn::make('rows_skipped')->label('Already sent')->numeric()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('emails_count')->label('E-mails')->numeric(),
                TextColumn::make('sent_count')->label('Sent')->numeric(),
                TextColumn::make('failed_count')->label('Failed')->numeric()
                    ->color(fn (int $state) => $state > 0 ? 'danger' : null),
                TextColumn::make('window_start')
                    ->label(':last_run_at')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('duration')
                    ->state(fn (ScheduledNotificationRun $record) => $record->finished_at && $record->started_at
                        ? $record->started_at->diffForHumans($record->finished_at, ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'short' => true])
                        : null)
                    ->placeholder('-'),
                TextColumn::make('error_message')
                    ->label('Error')
                    ->limit(80)
                    ->tooltip(fn (ScheduledNotificationRun $record) => $record->error_message)
                    ->color('danger')
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('status')->options(ScheduledNotificationRun::STATUS_LABELS),
            ]);
    }
}
