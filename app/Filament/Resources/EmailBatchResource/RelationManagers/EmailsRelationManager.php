<?php

namespace App\Filament\Resources\EmailBatchResource\RelationManagers;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use App\Models\Email;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class EmailsRelationManager extends RelationManager
{
    protected static string $relationship = 'Emails';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('email_batch_id')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('to_address')
                    ->label('To Address')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('subject')
                    ->label('Subject')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->colors([
                        'primary' => 'pending',
                        'success' => 'sent',
                        'danger' => 'failed',
                    ])
                    ->sortable()
                    ->searchable(),
                TextColumn::make('generated_attachments')
                    ->label('Attachments')
                    ->html() // Allow rendering HTML (like <br>)
                    ->tooltip('Files generated for this email.')
                    ->getStateUsing(function (Email $record): string {
                        // Links use the e-mail's own attachment list (personalized PDFs first,
                        // then static files). The download route checks ownership.
                        $attachments = array_values($record->attachments ?? []);

                        if ($attachments === []) {
                            return 'No attachments.';
                        }

                        $svg = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>';
                        $icon = '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" alt="icon" style="width:24px;height:24px;display:inline-block;vertical-align:middle;" />';

                        $output = [];
                        foreach ($attachments as $index => $path) {
                            $url = e(route('attachments.download', ['email' => $record->id, 'index' => $index]));
                            $filename = e(basename((string) $path));
                            $output[] = "<a href=\"{$url}\" target=\"_blank\" rel=\"noopener\" title=\"{$filename}\">{$icon}</a>";
                        }

                        return implode(' ', $output);
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
            ])
            ->recordActions([
            ])
            ->toolbarActions([
            ]);
    }
}
