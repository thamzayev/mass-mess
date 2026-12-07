<?php

namespace App\Models;

use App\Services\Notifications\ScheduleBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A query on an external database, turned into e-mails on a schedule.
 *
 * send_mode:
 *  - per_row: one e-mail per row returned by the query.
 *  - per_recipient: rows with the same To/CC/BCC are combined into one e-mail,
 *    optionally split into sections by group_by_column (e.g. one section per PO).
 */
class ScheduledNotification extends Model
{
    public const MODE_PER_ROW = 'per_row';

    public const MODE_PER_RECIPIENT = 'per_recipient';

    protected $fillable = [
        'name', 'description', 'database_connection_id', 'smtp_configuration_id',
        'query', 'columns', 'send_mode', 'group_by_column', 'unique_key_column',
        'email_to', 'email_cc', 'email_bcc', 'email_subject', 'email_body',
        'schedule', 'timezone', 'is_active',
    ];

    protected $casts = [
        'columns' => 'array',
        'schedule' => 'array',
        'is_active' => 'boolean',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
        'last_success_at' => 'datetime',
        'consecutive_failures' => 'integer',
    ];

    protected static function booted(): void
    {
        // Keep the cron expression and the next run time in step with the schedule.
        static::saving(function (ScheduledNotification $notification) {
            $builder = app(ScheduleBuilder::class);
            $notification->timezone = $notification->timezone ?: config('app.timezone');
            $notification->cron_expression = $builder->toCron($notification->schedule ?? []);

            if (! $notification->is_active) {
                $notification->next_run_at = null;
            } elseif ($notification->next_run_at === null
                || $notification->isDirty(['schedule', 'cron_expression', 'timezone', 'is_active'])) {
                $notification->next_run_at = $builder->nextRunAt($notification->cron_expression, $notification->timezone);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function databaseConnection(): BelongsTo
    {
        return $this->belongsTo(DatabaseConnection::class);
    }

    public function smtpConfiguration(): BelongsTo
    {
        return $this->belongsTo(SmtpConfiguration::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ScheduledNotificationRun::class);
    }

    public function latestRun(): HasOne
    {
        return $this->hasOne(ScheduledNotificationRun::class)->latestOfMany();
    }

    public function emails(): HasManyThrough
    {
        return $this->hasManyThrough(Email::class, ScheduledNotificationRun::class);
    }

    public function isPerRecipient(): bool
    {
        return $this->send_mode === self::MODE_PER_RECIPIENT;
    }

    /**
     * The connection and SMTP configuration must belong to the notification's owner.
     */
    public function hasConsistentOwnership(): bool
    {
        return $this->databaseConnection?->user_id === $this->user_id
            && $this->smtpConfiguration?->user_id === $this->user_id;
    }
}
