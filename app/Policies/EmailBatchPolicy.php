<?php

namespace App\Policies;

use App\Models\EmailBatch;
use App\Models\User;

/**
 * Users manage only their own batches.
 */
class EmailBatchPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, EmailBatch $batch): bool
    {
        return $batch->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, EmailBatch $batch): bool
    {
        return $batch->user_id === $user->id;
    }

    public function delete(User $user, EmailBatch $batch): bool
    {
        return $batch->user_id === $user->id;
    }

    public function deleteAny(User $user): bool
    {
        // Bulk actions run against the resource query, which is already
        // scoped to the current user's batches.
        return true;
    }
}
