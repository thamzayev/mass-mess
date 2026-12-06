<?php

namespace App\Filament\Resources\UserResource\RelationManagers;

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
    protected static string $relationship = 'emailBatches'; // Ensure relation exists in User model

     protected static ?string $navigationTitle = 'Email Batches';

    public function form(Schema $schema): Schema
    {
        // Read-only form for viewing batch details
        return $schema
            ->components([
                TextInput::make('status')->readOnly(),
                TextInput::make('total_recipients')->readOnly()->numeric(),
                DateTimePicker::make('created_at')->readOnly(),
                // Add more fields if needed for view
            ]);
    }

    public function table(Table $table): Table
    {
        // Reuse columns from EmailBatchResource table
        return $table
            ->recordTitleAttribute('status')
            ->columns([
                 TextColumn::make('id')
                     ->label('Batch ID')
                     ->sortable(),
                 TextColumn::make('smtpConfiguration.name') // Show related config name
                    ->label('SMTP Config')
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
                // Tables\Actions\CreateAction::make(), // Cannot create from here
            ])
            ->recordActions([
                 Action::make('view_batch')
                     ->label('View Batch')
                     ->icon('heroicon-o-eye')
                     ->url(fn ($record) => EmailBatchResource::getUrl('view', ['record' => $record])),
                // Tables\Actions\DeleteAction::make(), // Use delete if you want to delete the batch itself
            ])
            ->toolbarActions([
                // Tables\Actions\BulkActionGroup::make([
                //     Tables\Actions\DeleteBulkAction::make(),
                // ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
