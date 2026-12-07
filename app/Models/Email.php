<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Email extends Model
{
    protected $fillable = [
        'email_batch_id',
        'scheduled_notification_run_id',
        'user_id',
        'to_address',
        'cc_address',
        'bcc_address',
        'subject',
        'body',
        'attachments',
        'status',
        'sent_at',
        'error_message',
    ];

    protected $casts = [
        'attachments' => 'array', // Store attachments as JSON
        'sent_at' => 'datetime',
    ];

    public function email_batch()
    {
        return $this->belongsTo(EmailBatch::class);
    }

    public function scheduledNotificationRun()
    {
        return $this->belongsTo(ScheduledNotificationRun::class);
    }

    /**
     * The SMTP configuration the e-mail is sent with: its batch's, or its notification's.
     */
    public function resolveSmtpConfiguration(): ?SmtpConfiguration
    {
        if ($this->email_batch_id) {
            return $this->email_batch?->smtpConfiguration;
        }

        return $this->scheduledNotificationRun?->scheduledNotification?->smtpConfiguration;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
