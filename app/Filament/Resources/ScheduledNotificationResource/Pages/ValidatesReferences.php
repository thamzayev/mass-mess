<?php

namespace App\Filament\Resources\ScheduledNotificationResource\Pages;

use App\Models\DatabaseConnection;
use App\Models\SmtpConfiguration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The database connection and SMTP configuration must be the user's own.
 */
trait ValidatesReferences
{
    protected function assertOwnedReferences(array $data): void
    {
        $errors = [];

        if (! DatabaseConnection::whereKey($data['database_connection_id'] ?? null)->where('user_id', Auth::id())->exists()) {
            $errors['data.database_connection_id'] = 'Choose one of your database connections.';
        }

        if (! SmtpConfiguration::whereKey($data['smtp_configuration_id'] ?? null)->where('user_id', Auth::id())->exists()) {
            $errors['data.smtp_configuration_id'] = 'Choose one of your SMTP configurations.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
