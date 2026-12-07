<?php

namespace App\Policies;

use App\Models\ScheduledNotificationRun;
use App\Models\User;

/**
 * Runs are created by the scheduler only, and visible to the notification's owner.
 */
class ScheduledNotificationRunPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ScheduledNotificationRun $run): bool
    {
        return $run->scheduledNotification?->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ScheduledNotificationRun $run): bool
    {
        return false;
    }

    public function delete(User $user, ScheduledNotificationRun $run): bool
    {
        return $this->view($user, $run);
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }
}
