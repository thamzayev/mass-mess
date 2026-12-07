<?php

namespace App\Policies;

use App\Models\DatabaseConnection;
use App\Models\User;

/**
 * Database connections hold credentials: only their owner may see, use or change them.
 */
class DatabaseConnectionPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, DatabaseConnection $connection): bool
    {
        return $connection->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, DatabaseConnection $connection): bool
    {
        return $connection->user_id === $user->id;
    }

    public function delete(User $user, DatabaseConnection $connection): bool
    {
        // Notifications that use the connection must be moved or deleted first.
        return $connection->user_id === $user->id && ! $connection->scheduledNotifications()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }
}
