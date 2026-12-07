<?php

namespace Tests\Concerns;

use App\Models\DatabaseConnection;
use App\Models\ScheduledNotification;
use App\Models\User;
use Tests\Support\FakeExternalDatabaseDriver;

trait CreatesScheduledNotifications
{
    use CreatesBatches;

    protected function useFakeDatabaseDriver(): void
    {
        FakeExternalDatabaseDriver::reset();
        config(['massmess.external_databases.drivers.fake' => FakeExternalDatabaseDriver::class]);
    }

    protected function makeConnection(User $user, array $overrides = []): DatabaseConnection
    {
        return DatabaseConnection::forceCreate(array_merge([
            'user_id' => $user->id,
            'name' => 'ERP',
            'driver' => 'fake',
            'host' => 'db.example.test',
            'port' => 1521,
            'database' => 'ORCLPDB1',
            'username' => 'reader',
            'password' => 'super-secret-db-password',
            'options' => ['connect_by' => 'service_name'],
        ], $overrides));
    }

    protected function makeNotification(User $user, array $overrides = []): ScheduledNotification
    {
        $notification = new ScheduledNotification;
        $notification->forceFill(array_merge([
            'user_id' => $user->id,
            'name' => 'Pending approvals',
            'database_connection_id' => $this->makeConnection($user)->id,
            'smtp_configuration_id' => $this->makeSmtp($user)->id,
            'query' => 'SELECT * FROM approvals',
            'send_mode' => ScheduledNotification::MODE_PER_ROW,
            'email_to' => '[[ EMAIL ]]',
            'email_subject' => 'Document [[ DOC_ID ]]',
            'email_body' => '<p>Document [[ DOC_ID ]] is waiting.</p>',
            'schedule' => ['frequency' => 'minutes', 'every_minutes' => 15],
            'timezone' => 'UTC',
            'is_active' => true,
        ], $overrides));
        $notification->save();

        return $notification;
    }
}
