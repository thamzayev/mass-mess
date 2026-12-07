<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Connection details of an external database that scheduled notifications query.
 * Like SMTP configurations, it holds credentials: only its owner may use it.
 */
class DatabaseConnection extends Model
{
    public const DRIVER_LABELS = [
        'oracle' => 'Oracle',
    ];

    protected $fillable = [
        'name', 'driver', 'host', 'port', 'database', 'username', 'password', 'options',
    ];

    protected $casts = [
        'password' => 'encrypted',
        'options' => 'array',
        'port' => 'integer',
        'last_tested_at' => 'datetime',
        'last_test_succeeded' => 'boolean',
    ];

    // Never include the password when the model is serialized (arrays, JSON, logs, queue payloads).
    protected $hidden = [
        'password',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scheduledNotifications(): HasMany
    {
        return $this->hasMany(ScheduledNotification::class);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->options ?? [], $key, $default);
    }

    /**
     * Drivers listed in config/massmess.php, as [key => label].
     *
     * @return array<string, string>
     */
    public static function driverOptions(): array
    {
        $keys = array_keys(config('massmess.external_databases.drivers', []));

        return collect($keys)
            ->mapWithKeys(fn (string $key) => [$key => self::DRIVER_LABELS[$key] ?? ucfirst($key)])
            ->all();
    }
}
