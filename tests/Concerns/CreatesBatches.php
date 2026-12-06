<?php

namespace Tests\Concerns;

use App\Models\Email;
use App\Models\EmailBatch;
use App\Models\SmtpConfiguration;
use App\Models\User;

trait CreatesBatches
{
    protected function makeSmtp(User $user, array $overrides = []): SmtpConfiguration
    {
        return SmtpConfiguration::forceCreate(array_merge([
            'user_id' => $user->id,
            'name' => 'Test SMTP',
            'host' => 'smtp.example.test',
            'port' => 587,
            'username' => 'mailer',
            'password' => 'super-secret-smtp-password',
            'encryption' => 'tls',
            'from_address' => 'sender@example.test',
            'from_name' => 'Sender',
        ], $overrides));
    }

    protected function makeBatch(User $user, array $overrides = []): EmailBatch
    {
        return EmailBatch::forceCreate(array_merge([
            'user_id' => $user->id,
            'name' => 'Test batch',
            'smtp_configuration_id' => $this->makeSmtp($user)->id,
            'csv_file_path' => 'csv-uploads/test.csv',
            'email_to' => '[[email]]',
            'email_subject' => 'Hello [[name]]',
            'email_body' => '<p>Hello [[name]]</p>',
            'data_headers' => ['name', 'email'],
            'data_rows' => [1 => ['name' => 'Alice', 'email' => 'alice@example.test']],
            'status' => 'draft',
            'total_recipients' => 1,
            'tracking_enabled' => false,
        ], $overrides));
    }

    protected function makeEmail(EmailBatch $batch, array $overrides = []): Email
    {
        return Email::forceCreate(array_merge([
            'email_batch_id' => $batch->id,
            'user_id' => $batch->user_id,
            'to_address' => 'alice@example.test',
            'subject' => 'Hello',
            'body' => '<p>Hello</p>',
            'attachments' => [],
            'status' => 'pending',
        ], $overrides));
    }
}
