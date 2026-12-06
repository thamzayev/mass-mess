<?php

namespace App\Policies;

use App\Models\Email;
use App\Models\User;

/**
 * Generated e-mails belong to the owner of their batch.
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
        $batchOwnerId = $email->email_batch?->user_id;

        return $batchOwnerId !== null && $batchOwnerId === $user->id;
    }
}
