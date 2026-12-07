<?php

namespace App\Policies;

use App\Models\SmtpConfiguration;
use App\Models\User;

/**
 * SMTP configurations hold credentials: only their owner may see or change them.
 */
class SmtpConfigurationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SmtpConfiguration $config): bool
    {
        return $config->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, SmtpConfiguration $config): bool
    {
        return $config->user_id === $user->id;
    }

    public function delete(User $user, SmtpConfiguration $config): bool
    {
        // Scheduled notifications that send with it must be changed or deleted first.
        return $config->user_id === $user->id && ! $config->scheduledNotifications()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }
}
