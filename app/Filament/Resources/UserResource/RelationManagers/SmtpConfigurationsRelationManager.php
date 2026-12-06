<?php

namespace App\Filament\Resources\UserResource\RelationManagers;

use Filament\Schemas\Schema;
use App\Filament\Resources\SmtpConfigurationResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\ViewAction;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class SmtpConfigurationsRelationManager extends RelationManager
{
    protected static string $relationship = 'smtpConfigurations'; // Ensure relation exists in User model

    protected static ?string $navigationTitle = 'SMTP Configurations';

    public function form(Schema $schema): Schema
    {
        // Use form from SmtpConfigurationResource for consistency (read-only view)
        return SmtpConfigurationResource::form($schema)
            ->disabled(); // Make fields read-only
    }

    public function table(Table $table): Table
    {
         // Reuse columns from SmtpConfigurationResource table
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('host'),
                TextColumn::make('from_address')
                     ->label('From Address'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                // Tables\Actions\CreateAction::make(), // Don't create from here
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('edit_config')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil')
                    ->url(fn ($record) => SmtpConfigurationResource::getUrl('edit', ['record' => $record])),
                // Tables\Actions\DetachAction::make(), // Use detach if you only want to unlink
                // Tables\Actions\DeleteAction::make(), // Use delete if you want to delete the config itself
            ])
            ->toolbarActions([
                // Tables\Actions\BulkActionGroup::make([
                //     Tables\Actions\DeleteBulkAction::make(),
                // ]),
            ]);
    }
}
