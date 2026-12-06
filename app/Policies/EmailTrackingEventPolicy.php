<?php

namespace App\Policies;

use App\Models\EmailTrackingEvent;
use App\Models\User;

/**
 * Tracking events are recorded by the system: they can be read and deleted
 * by the batch owner, but never created or edited by hand.
 */
class EmailTrackingEventPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, EmailTrackingEvent $event): bool
    {
        return $this->owns($user, $event);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, EmailTrackingEvent $event): bool
    {
        return false;
    }

    public function delete(User $user, EmailTrackingEvent $event): bool
    {
        return $this->owns($user, $event);
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }

    private function owns(User $user, EmailTrackingEvent $event): bool
    {
        $batchOwnerId = $event->emailBatch?->user_id;

        return $batchOwnerId !== null && $batchOwnerId === $user->id;
    }
}
