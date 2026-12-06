<?php

namespace App\Filament\Resources\EmailBatchResource\RelationManagers;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\DateTimePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\ViewAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class PersonalizedAttachmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'personalizedAttachments';

    protected static ?string $navigationTitle = 'Personalized Attachments';


    public function form(Schema $schema): Schema
    {
         // Read-only form for viewing details
        return $schema
            ->components([
                TextInput::make('recipient_identifier')
                    ->readOnly(),
                RichEditor::make('header')
                    ->readOnly(),
                RichEditor::make('template')
                    ->readOnly(),
                RichEditor::make('footer')
                    ->readOnly(),
                TextInput::make('filename')
                    ->readOnly(),
                 DateTimePicker::make('created_at')
                    ->readOnly(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('recipient_identifier')
            ->columns([
                TextColumn::make('filename')
                     ->searchable()
                     ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                // Add filters if needed
            ])
            ->headerActions([
                // Tables\Actions\CreateAction::make(), // Generated automatically, cannot create manually
            ])
            ->recordActions([
                 ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
             ->defaultSort('created_at', 'asc'); // Or sort by recipient_identifier
    }
}
