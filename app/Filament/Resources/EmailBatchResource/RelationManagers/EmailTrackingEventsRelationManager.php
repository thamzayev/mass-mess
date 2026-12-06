<?php

namespace App\Filament\Resources\EmailBatchResource\RelationManagers;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\ViewAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class EmailTrackingEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'trackingEvents';

    protected static ?string $navigationTitle = 'Tracking Events';

    public function form(Schema $schema): Schema
    {
        // Usually read-only view in relation manager
        return $schema
            ->components([
                 TextInput::make('recipient_identifier')->readOnly(),
                 TextInput::make('type')->readOnly(),
                 DateTimePicker::make('tracked_at')->readOnly(),
                 TextInput::make('ip_address')->readOnly(),
                 Textarea::make('user_agent')->readOnly()->columnSpanFull(),
                 Textarea::make('link_url')->readOnly()->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
         // Reuse columns from EmailTrackingEventResource table for consistency
         return $table
             ->recordTitleAttribute('recipient_identifier') // Or another suitable attribute
             ->columns([
                TextColumn::make('recipient_identifier')
                    ->searchable(),
                TextColumn::make('type')
                    ->badge()
                    ->colors([
                        'success' => 'open',
                        'info' => 'click',
                    ]),
                TextColumn::make('link_url')
                    ->label('Clicked URL')
                    ->limit(50)
                    ->tooltip(fn ($record) => $record?->link_url)
                    ->visible(fn ($record) => $record?->type === 'click'),
                TextColumn::make('tracked_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('ip_address')
                    ->toggleable(isToggledHiddenByDefault: true),
             ])
             ->filters([
                 SelectFilter::make('type')
                    ->options([
                        'open' => 'Open',
                        'click' => 'Click',
                    ]),
             ])
             ->headerActions([
                 // Tables\Actions\CreateAction::make(), // Don't allow creating from here
             ])
             ->recordActions([
                  ViewAction::make(),
                 // Tables\Actions\EditAction::make(), // Don't allow editing
                 // Tables\Actions\DeleteAction::make(), // Maybe allow deleting?
             ])
             ->toolbarActions([
                 // Tables\Actions\BulkActionGroup::make([
                 //     Tables\Actions\DeleteBulkAction::make(),
                 // ]),
             ])
             ->defaultSort('tracked_at', 'desc');
    }
}
