<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScheduledNotificationRun extends Model
{
    use Prunable;

    public const STATUS_RUNNING = 'running';

    public const STATUS_SENDING = 'sending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const STATUS_NO_DATA = 'no_data';

    public const STATUS_FAILED = 'failed';

    public const STATUS_LABELS = [
        self::STATUS_RUNNING => 'Running',
        self::STATUS_SENDING => 'Sending',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_COMPLETED_WITH_ERRORS => 'Completed with errors',
        self::STATUS_NO_DATA => 'Nothing to send',
        self::STATUS_FAILED => 'Failed',
    ];

    public const STATUS_COLORS = [
        self::STATUS_RUNNING => 'info',
        self::STATUS_SENDING => 'info',
        self::STATUS_COMPLETED => 'success',
        self::STATUS_COMPLETED_WITH_ERRORS => 'warning',
        self::STATUS_NO_DATA => 'gray',
        self::STATUS_FAILED => 'danger',
    ];

    protected $fillable = [
        'scheduled_notification_id', 'trigger', 'status', 'scheduled_for', 'window_start',
        'started_at', 'finished_at', 'rows_fetched', 'rows_skipped', 'emails_count',
        'sent_count', 'failed_count', 'error_message',
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'window_start' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function scheduledNotification(): BelongsTo
    {
        return $this->belongsTo(ScheduledNotification::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(Email::class);
    }

    /**
     * Old runs are deleted by `model:prune`; their e-mails go with them (foreign key cascade).
     */
    public function prunable(): Builder
    {
        $days = max(1, (int) config('massmess.scheduled_notifications.retention_days', 30));

        return static::where('created_at', '<', now()->subDays($days));
    }

    /**
     * Recounts the run's e-mails and sets the final status once none is pending.
     * Called when the run's sending batch finishes, and after an e-mail is resent.
     */
    public function refreshCounts(): void
    {
        $counts = $this->emails()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sent = (int) ($counts['sent'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $pending = (int) ($counts['pending'] ?? 0);

        $attributes = ['sent_count' => $sent, 'failed_count' => $failed];

        // Once nothing is pending, the status follows the e-mails (also after a failed e-mail is resent).
        if ($pending === 0 && $this->emails_count > 0 && $this->status !== self::STATUS_RUNNING) {
            $attributes['status'] = match (true) {
                $failed === 0 => self::STATUS_COMPLETED,
                $sent === 0 => self::STATUS_FAILED,
                default => self::STATUS_COMPLETED_WITH_ERRORS,
            };
            $attributes['finished_at'] = $this->finished_at ?? now();
        }

        $this->update($attributes);

        if (isset($attributes['status'])) {
            $this->scheduledNotification?->forceFill(['last_status' => $attributes['status']])->saveQuietly();
        }
    }
}
