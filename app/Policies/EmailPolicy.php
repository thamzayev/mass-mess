<?php

namespace App\Policies;

use App\Models\Email;
use App\Models\User;

/**
 * Generated e-mails belong to the owner of their batch or scheduled notification.
 */
class EmailPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Email $email): bool
    {
        return $this->owns($user, $email);
    }

    public function create(User $user): bool
    {
        // E-mails are only created by the batch generation job.
        return false;
    }

    public function update(User $user, Email $email): bool
    {
        return $this->owns($user, $email);
    }

    public function delete(User $user, Email $email): bool
    {
        return $this->owns($user, $email);
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }

    /**
     * Download one of the e-mail's attachments.
     */
    public function downloadAttachment(User $user, Email $email): bool
    {
        return $this->owns($user, $email);
    }

    private function owns(User $user, Email $email): bool
    {
        $ownerId = $email->email_batch_id
            ? $email->email_batch?->user_id
            : $email->scheduledNotificationRun?->scheduledNotification?->user_id;

        return $ownerId !== null && $ownerId === $user->id;
    }
}
