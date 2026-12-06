<?php

namespace App\Filament\Resources\SmtpConfigurationResource\RelationManagers;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\DateTimePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\Action;
use App\Filament\Resources\EmailBatchResource;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class EmailBatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'emailBatches';

    // Optional: Define a navigation title if needed, usually inferred
    // protected static ?string $navigationTitle = 'Related Email Batches';

    public function form(Schema $schema): Schema
    {
        // Usually, you don't edit batches from the SMTP config relation manager
        // This form is primarily for viewing details if a modal view is used
        return $schema
            ->components([
                TextInput::make('status')
                    ->required()
                    ->maxLength(255)
                    ->readOnly(),
                TextInput::make('total_recipients')
                     ->numeric()
                     ->readOnly(),
                DateTimePicker::make('created_at')
                     ->readOnly(),
            ]);
    }

    public function table(Table $table): Table
    {
        // Use relevant columns from EmailBatchResource's table
        return $table
            ->recordTitleAttribute('status') // Or 'id', 'created_at'
            ->columns([
                 TextColumn::make('id')
                     ->label('Batch ID')
                     ->sortable(),
                 TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'primary' => 'pending',
                        'warning' => fn ($state): bool => in_array($state, ['generating', 'sending']),
                        'success' => 'sent',
                        'danger' => 'failed',
                    ]),
                TextColumn::make('total_recipients')
                    ->numeric(),
                TextColumn::make('sent_count')
                    ->numeric(),
                TextColumn::make('failed_count')
                    ->numeric(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                // Add filters if needed, e.g., by status
                 SelectFilter::make('status')
                     ->options([
                        'pending' => 'Pending',
                        'generating' => 'Generating',
                        'sending' => 'Sending',
                        'sent' => 'Sent',
                        'failed' => 'Failed',
                     ]),
            ])
            ->headerActions([
                // Tables\Actions\CreateAction::make(), // Don't allow creating batches from here
            ])
            ->recordActions([
                 // Link to view the actual batch resource
                 Action::make('view_batch')
                     ->label('View Batch')
                     ->icon('heroicon-o-eye')
                     ->url(fn ($record) => EmailBatchResource::getUrl('view', ['record' => $record])),
                 // Tables\Actions\EditAction::make(), // Don't edit from here
                 // Tables\Actions\DeleteAction::make(), // Deleting SMTP config should cascade or restrict
            ])
            ->toolbarActions([
                // Tables\Actions\BulkActionGroup::make([
                //     Tables\Actions\DeleteBulkAction::make(),
                // ]),
            ])
             ->defaultSort('created_at', 'desc');
    }
}
