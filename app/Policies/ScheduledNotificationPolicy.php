<?php

namespace App\Policies;

use App\Models\ScheduledNotification;
use App\Models\User;

/**
 * Scheduled notifications belong to the user who created them.
 */
class ScheduledNotificationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ScheduledNotification $notification): bool
    {
        return $notification->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, ScheduledNotification $notification): bool
    {
        return $notification->user_id === $user->id;
    }

    public function delete(User $user, ScheduledNotification $notification): bool
    {
        return $notification->user_id === $user->id;
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }
}
