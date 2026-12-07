<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Forms\Components\Placeholder;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\SmtpConfigurationResource\Pages\ListSmtpConfigurations;
use App\Filament\Resources\SmtpConfigurationResource\Pages\CreateSmtpConfiguration;
use App\Filament\Resources\SmtpConfigurationResource\Pages\EditSmtpConfiguration;
use App\Filament\Resources\SmtpConfigurationResource\Pages;
use App\Models\SmtpConfiguration;
use App\Services\RateLimitService;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth; // Needed for scoping query

class SmtpConfigurationResource extends Resource
{
    protected static ?string $model = SmtpConfiguration::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-server-stack'; // Choose an icon

    protected static string | \UnitEnum | null $navigationGroup = 'Settings'; // Group in sidebar

    // Scope queries to the logged-in user
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('user_id', Auth::id());
    }

    public static function form(Schema $schema): Schema
    {
        // Inject RateLimitService to get provider suggestions
        $rateLimitService = app(RateLimitService::class);
        $providerLimits = $rateLimitService->getSuggestedRateLimits();
        $providerOptions = array_keys($providerLimits); // Get just the names for select options

        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Grid::make(2) // Grid for better layout
                    ->schema([
                        TextInput::make('host')
                            ->required()
                            ->maxLength(255)
                            // Hostname or IP only: no scheme, path, spaces or port.
                            ->regex('/^[A-Za-z0-9.\-]+$/'),
                        TextInput::make('port')
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(65535),
                    ]),
                 Grid::make(2)
                    ->schema([
                        TextInput::make('username')
                            ->maxLength(255),
                        // The stored password is never sent to the browser. Leave it
                        // empty when editing to keep the current one.
                        TextInput::make('password')
                            ->password()
                            ->maxLength(255)
                            ->formatStateUsing(fn (): ?string => null)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->placeholder(fn (string $operation): ?string => $operation === 'edit' ? 'Unchanged' : null),
                    ]),
                 Grid::make(2)
                    ->schema([
                        Select::make('encryption')
                            ->options([
                                'tls' => 'TLS',
                                'ssl' => 'SSL',
                            ])
                            ->placeholder('None'), // Allow null
                         Select::make('provider_suggestion') // Helper field
                            ->label('Common Provider')
                            ->options(array_combine($providerOptions, $providerOptions)) // Use provider names for options
                            ->placeholder('Select a provider for rate limit info')
                            ->live() // Update the form when changed
                            ->afterStateUpdated(function (Set $set, ?string $state) use ($providerLimits) {
                                // You might pre-fill common settings here if needed
                                // e.g., if ($state === 'Gmail') { $set('host', 'smtp.gmail.com'); ... }
                            })
                            ->dehydrated(false), // Don't save this field
                    ]),
                 // Display rate limit info based on provider selection
                 Placeholder::make('rate_limit_info')
                     ->label('Suggested Rate Limit')
                     ->content(function (Get $get) use ($providerLimits): string {
                        $provider = $get('provider_suggestion');
                        return $provider && isset($providerLimits[$provider])
                            ? $providerLimits[$provider]
                            : 'Select a common provider above to see suggested limits.';
                     })
                     ->visible(fn (Get $get): bool => (bool)$get('provider_suggestion')), // Only show if provider is selected
                  Grid::make(2)
                    ->schema([
                        TextInput::make('from_address')
                            ->label('Default From Email Address')
                            ->email()
                            ->required()
                            ->maxLength(255),
                        TextInput::make('from_name')
                            ->label('Default From Name')
                            ->maxLength(255),
                    ]),

            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('host')
                    ->searchable(),
                TextColumn::make('port'),
                TextColumn::make('from_address')
                     ->label('From Address')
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
                // Add filters if needed
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //RelationManagers\EmailBatchesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSmtpConfigurations::route('/'),
            'create' => CreateSmtpConfiguration::route('/create'),
            'edit' => EditSmtpConfiguration::route('/{record}/edit'),
        ];
    }
}
