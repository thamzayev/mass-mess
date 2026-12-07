<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DatabaseConnectionResource\Pages\CreateDatabaseConnection;
use App\Filament\Resources\DatabaseConnectionResource\Pages\EditDatabaseConnection;
use App\Filament\Resources\DatabaseConnectionResource\Pages\ListDatabaseConnections;
use App\Models\DatabaseConnection;
use App\Services\ExternalDatabase\ExternalDatabaseManager;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

class DatabaseConnectionResource extends Resource
{
    protected static ?string $model = DatabaseConnection::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('user_id', Auth::id());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Connection')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->placeholder('e.g. ERP production (read-only)'),
                    Select::make('driver')
                        ->label('Database type')
                        ->options(fn () => DatabaseConnection::driverOptions())
                        ->default('oracle')
                        ->required()
                        ->selectablePlaceholder(false)
                        ->live(),
                    Radio::make('options.connect_by')
                        ->label('Connect using')
                        ->options([
                            'service_name' => 'Host and service name',
                            'sid' => 'Host and SID',
                            'connect_string' => 'Connect string or TNS alias',
                        ])
                        ->default('service_name')
                        ->inline()
                        ->live()
                        ->columnSpanFull(),
                    TextInput::make('host')
                        ->required(fn (Get $get) => $get('options.connect_by') !== 'connect_string')
                        ->visible(fn (Get $get) => $get('options.connect_by') !== 'connect_string')
                        ->maxLength(255)
                        // Hostname or IP only: no scheme, port, spaces or descriptor syntax.
                        ->regex('/^[A-Za-z0-9.\-]+$/')
                        ->placeholder('db.example.com'),
                    TextInput::make('port')
                        ->visible(fn (Get $get) => $get('options.connect_by') !== 'connect_string')
                        ->integer()
                        ->minValue(1)
                        ->maxValue(65535)
                        ->default(1521),
                    TextInput::make('database')
                        ->label(fn (Get $get) => $get('options.connect_by') === 'sid' ? 'SID' : 'Service name')
                        ->required(fn (Get $get) => $get('options.connect_by') !== 'connect_string')
                        ->visible(fn (Get $get) => $get('options.connect_by') !== 'connect_string')
                        ->maxLength(255)
                        ->regex('/^[A-Za-z0-9_.$#\-]+$/')
                        ->placeholder(fn (Get $get) => $get('options.connect_by') === 'sid' ? 'ORCL' : 'ORCLPDB1'),
                    Textarea::make('options.connect_string')
                        ->label('Connect string')
                        ->required(fn (Get $get) => $get('options.connect_by') === 'connect_string')
                        ->visible(fn (Get $get) => $get('options.connect_by') === 'connect_string')
                        ->maxLength(2000)
                        ->rows(3)
                        ->placeholder("db.example.com:1521/ORCLPDB1\nor (DESCRIPTION=(ADDRESS=(PROTOCOL=TCP)(HOST=db.example.com)(PORT=1521))(CONNECT_DATA=(SERVICE_NAME=ORCLPDB1)))\nor a TNS alias from the server's tnsnames.ora")
                        ->columnSpanFull(),
                ]),
            Section::make('Credentials')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    Callout::make('Use a read-only database account')
                        ->description('Notifications only run SELECT queries, in a read-only transaction. A database user that can only read the tables you need is the safest choice.')
                        ->info()
                        ->columnSpanFull(),
                    TextInput::make('username')
                        ->required()
                        ->maxLength(255)
                        ->autocomplete(false),
                    // The stored password is never sent to the browser. Leave it empty when editing to keep the current one.
                    TextInput::make('password')
                        ->password()
                        ->revealable()
                        ->maxLength(255)
                        ->required(fn (string $operation) => $operation === 'create')
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->placeholder(fn (string $operation): ?string => $operation === 'edit' ? 'Unchanged' : null),
                    Actions::make([
                        Action::make('testFormConnection')
                            ->label('Test connection')
                            ->icon('heroicon-o-bolt')
                            ->color('gray')
                            ->action(function (Get $get, ?DatabaseConnection $record) {
                                static::runTest(static::connectionFromState([
                                    'driver' => $get('driver'),
                                    'host' => $get('host'),
                                    'port' => $get('port'),
                                    'database' => $get('database'),
                                    'username' => $get('username'),
                                    'password' => $get('password'),
                                    'options' => [
                                        'connect_by' => $get('options.connect_by'),
                                        'connect_string' => $get('options.connect_string'),
                                    ],
                                ], $record));
                            }),
                    ])->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('driver')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => DatabaseConnection::DRIVER_LABELS[$state] ?? $state),
                TextColumn::make('target')
                    ->label('Database')
                    ->state(fn (DatabaseConnection $record) => $record->option('connect_by') === 'connect_string'
                        ? Str::limit((string) $record->option('connect_string'), 50)
                        : "{$record->host}:{$record->port}/{$record->database}"),
                TextColumn::make('username'),
                IconColumn::make('last_test_succeeded')
                    ->label('Last test')
                    ->boolean()
                    ->tooltip(fn (DatabaseConnection $record) => $record->last_tested_at
                        ? $record->last_tested_at->diffForHumans().': '.Str::limit((string) $record->last_test_message, 150)
                        : 'Not tested yet'),
                TextColumn::make('scheduled_notifications_count')
                    ->label('Notifications')
                    ->counts('scheduledNotifications'),
            ])
            ->recordActions([
                Action::make('test')
                    ->label('Test')
                    ->icon('heroicon-o-bolt')
                    ->color('gray')
                    ->action(fn (DatabaseConnection $record) => static::runTest($record, persist: true)),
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

    /**
     * An unsaved connection from form values; a blank password keeps the stored one.
     */
    public static function connectionFromState(array $state, ?DatabaseConnection $record = null): DatabaseConnection
    {
        $connection = $record ? $record->replicate() : new DatabaseConnection;
        $connection->user_id = $record?->user_id ?? Auth::id();

        if (! filled($state['password'] ?? null)) {
            unset($state['password']);
        }

        $connection->fill($state);

        return $connection;
    }

    public static function runTest(DatabaseConnection $connection, bool $persist = false): void
    {
        try {
            $message = app(ExternalDatabaseManager::class)->test($connection);
            $ok = true;
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $ok = false;
        }

        if ($persist && $connection->exists) {
            $connection->forceFill([
                'last_tested_at' => now(),
                'last_test_succeeded' => $ok,
                'last_test_message' => Str::limit($message, 1000),
            ])->save();
        }

        Notification::make()
            ->title($ok ? 'Connection works' : 'Connection failed')
            ->body($message)
            ->{$ok ? 'success' : 'danger'}()
            ->persistent(! $ok)
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDatabaseConnections::route('/'),
            'create' => CreateDatabaseConnection::route('/create'),
            'edit' => EditDatabaseConnection::route('/{record}/edit'),
        ];
    }
}
