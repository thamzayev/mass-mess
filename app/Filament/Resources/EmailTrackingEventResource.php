<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\ViewAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\EmailTrackingEventResource\Pages\ListEmailTrackingEvents;
use App\Filament\Resources\EmailTrackingEventResource\Pages\ViewEmailTrackingEvent;
use App\Filament\Resources\EmailTrackingEventResource\Pages;
use App\Models\EmailTrackingEvent;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class EmailTrackingEventResource extends Resource
{
    protected static ?string $model = EmailTrackingEvent::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-rectangle-stack';

    // Only show events that belong to the current user's batches.
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('emailBatch', fn (Builder $query) => $query->where('user_id', Auth::id()));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('email_batch_id')
                    ->relationship('emailBatch', 'id', fn (Builder $query) => $query->where('user_id', Auth::id()))
                    ->required(),
                TextInput::make('recipient_identifier')
                    ->required(),
                TextInput::make('type')
                    ->required(),
                DateTimePicker::make('tracked_at')
                    ->required(),
                TextInput::make('ip_address'),
                Textarea::make('user_agent')
                    ->columnSpanFull(),
                Textarea::make('link_url')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('emailBatch.id')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('recipient_identifier')
                    ->searchable(),
                TextColumn::make('type')
                    ->searchable(),
                TextColumn::make('tracked_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('ip_address')
                    ->searchable(),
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
                //
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailTrackingEvents::route('/'),
            'view' => ViewEmailTrackingEvent::route('/{record}'),
        ];
    }
}
