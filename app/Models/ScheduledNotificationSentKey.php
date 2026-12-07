<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A record (by its unique key column) that a scheduled notification already e-mailed.
 */
class ScheduledNotificationSentKey extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['scheduled_notification_id', 'key_hash', 'email_id'];

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
